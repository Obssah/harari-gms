<?php

use App\Actions\Letters\IssueLetters;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Letters, part c: the filer's letters and the public check of a letter's
| code on /api/v1 (C15, E04, FM-059; issue #276). Synthetic cases only.
*/

beforeEach(function () {
    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => '492107',
    ])->assertCreated();

    $this->case = $filed->json('case_id');
    $this->proof = $filed->json('proof');
});

afterEach(function () {
    DB::rollBack();
});

function letterApi(?string $proof = null): TestResponse
{
    $proof ??= test()->proof;
    $headers = $proof === '' ? [] : ['Authorization' => "Bearer {$proof}"];

    return test()->getJson('/api/v1/cases/'.test()->case.'/letters', $headers);
}

/** As the owner: closes the case for want of an answer (T20), issues its letter, then back to gms_citizen. */
function letterApiIssue(): string
{
    DB::statement('RESET ROLE');
    DB::update("UPDATE cases.cases SET locale = 'en' WHERE id = ?", [test()->case]);
    foreach (["state = 'awaiting_citizen'", "state = 'closed', closure_reason = 'no_response', closed_at = clock_timestamp()"] as $set) {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET {$set}, state_changed_at = clock_timestamp() WHERE id = ?", [test()->case]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    }
    app(IssueLetters::class)->handle();
    $code = (string) DB::scalar('SELECT verify_code FROM cases.letters WHERE case_id = ?', [test()->case]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $code;
}

it('lists no letters before a decision, and none without the case proof', function () {
    letterApi()->assertOk()->assertExactJson(['letters' => []])->assertHeader('Cache-Control', 'no-store, private');

    letterApi('')->assertNotFound()->assertJsonPath('message', __('api.case.not_found'));
    letterApi('not-a-proof')->assertNotFound();
});

it('gives the filer each issued letter with its content, code, hash and whether it is current', function () {
    $code = letterApiIssue();

    $response = letterApi()->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $letter = $response->json('letters.0');

    expect(count($response->json('letters')))->toBe(1)
        ->and(array_keys($letter))->toBe(['id', 'kind', 'locale', 'issued_on', 'verify_code', 'content_sha256', 'current', 'content'])
        ->and($letter['kind'])->toBe('t20')
        ->and($letter['locale'])->toBe('en')
        ->and($letter['verify_code'])->toBe($code)
        ->and($letter['current'])->toBeTrue()
        ->and($letter['issued_on'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and($letter['content']['reference'])->toBe(DB::scalar("SELECT content->>'reference' FROM citizen.case_letters(?::uuid, ?)", [test()->case, test()->proof]))
        ->and(array_column($letter['content']['paragraphs'], 'lang'))->toBe(['en', 'en', 'en'])
        ->and($letter['content_sha256'])->toBe(hash('sha256', (string) DB::scalar('SELECT content::text FROM citizen.case_letters(?::uuid, ?)', [test()->case, test()->proof])));
});

it('checks a code for anyone, without the content, the case or the person', function () {
    $code = letterApiIssue();
    $letter = letterApi()->json('letters.0');

    $this->getJson('/api/v1/letters/'.strtolower($code))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['issued_on' => $letter['issued_on'], 'content_sha256' => $letter['content_sha256'], 'current' => true]);

    $this->getJson('/api/v1/letters/ABCDEF0123456789ABCD')->assertNotFound()->assertJsonPath('message', __('api.letter.not_found'));
    $this->getJson('/api/v1/letters/'.str_repeat('A', 65))->assertNotFound();
});

it('keeps the code and the hash once the case is tombstoned, and shows no content', function () {
    $code = letterApiIssue();
    $before = letterApi()->json('letters.0');
    DB::statement('RESET ROLE');
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [test()->case]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    $after = letterApi()->json('letters.0');
    expect($after['content'])->toBeNull()
        ->and($after['verify_code'])->toBe($code)
        ->and($after['content_sha256'])->toBe($before['content_sha256']);
    $this->getJson("/api/v1/letters/{$code}")->assertOk()->assertJsonPath('content_sha256', $before['content_sha256']);
});

it('marks the older copy no longer current once a letter is issued again, for the filer and for the check', function () {
    $code = letterApiIssue();
    DB::statement('RESET ROLE');
    $supervisor = $this->staff('Supervisor LetterApi');
    $old = (string) DB::scalar('SELECT id FROM cases.letters WHERE case_id = ?', [test()->case]);
    DB::insert(
        "INSERT INTO cases.letters (case_id, kind, occasion_at, reissue_of, reissue_reason, requested_by)
         SELECT case_id, kind, occasion_at, id, 'Synthetic: the filer lost the letter.', ? FROM cases.letters WHERE id = ?",
        [$supervisor, $old],
    );
    app(IssueLetters::class)->handle();
    $newCode = (string) DB::scalar('SELECT verify_code FROM cases.letters WHERE reissue_of = ?', [$old]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    $letters = letterApi()->assertOk()->json('letters');
    expect(array_column($letters, 'verify_code'))->toBe([$code, $newCode])
        ->and(array_column($letters, 'current'))->toBe([false, true]);
    $this->getJson("/api/v1/letters/{$code}")->assertOk()->assertJsonPath('current', false);
    $this->getJson("/api/v1/letters/{$newCode}")->assertOk()->assertJsonPath('current', true);
});

it('does not ask the database about a code longer than any code', function () {
    DB::enableQueryLog();
    $this->getJson('/api/v1/letters/'.str_repeat('A', 65))->assertNotFound()->assertJsonPath('message', __('api.letter.not_found'));
    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'verify_letter'))->all())->toBe([]);
    DB::disableQueryLog();
});

it('limits the public check to its own rate per minute', function () {
    config(['gms.rate_limits.letter_check_per_minute' => 2]);

    $this->getJson('/api/v1/letters/ABCDEF0123456789ABCD')->assertNotFound();
    $this->getJson('/api/v1/letters/ABCDEF0123456789ABCD')->assertNotFound();
    $this->getJson('/api/v1/letters/ABCDEF0123456789ABCD')->assertStatus(429)->assertJsonPath('message', __('api.error.too_many'));
});
