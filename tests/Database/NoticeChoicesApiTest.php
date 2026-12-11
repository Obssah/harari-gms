<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The citizen's notice choices on /api/v1 (issue #144; screen A26),
| answered as the citizen database role, with the proof as a bearer token.
| Synthetic data only; no answer names a contact.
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

/** A request to the case's notice choices, with its proof or with $proof. */
function nchApi(string $method, array $data = [], ?string $proof = null): TestResponse
{
    $proof ??= test()->proof;
    $headers = $proof === '' ? [] : ['Authorization' => "Bearer {$proof}"];

    return test()->json($method, '/api/v1/cases/'.test()->case.'/notices', $data, $headers);
}

/** Runs $sql as the owner, then back to gms_citizen. */
function nchAsOwner(string $sql, array $bindings = []): mixed
{
    DB::statement('RESET ROLE');
    $result = DB::scalar($sql, $bindings);
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $result;
}

/** A sealed contact for the case, as confidential filing stores it (synthetic ciphertext). */
function nchContact(string $channel): void
{
    nchAsOwner(
        "INSERT INTO identity.vault_contacts (case_id, channel, contact_enc, key_id, wrapped_dek) VALUES (?, ?, 'v1.c3ludGhldGlj.bm9uY2U.dGFn', 'contact-kek', 'synthetic-dek') RETURNING case_id",
        [test()->case, $channel],
    );
}

it('starts with every channel off, push the only one an anonymous case can use, never cached', function () {
    $response = nchApi('GET')->assertOk()
        ->assertExactJson(['channels' => [], 'discreet' => false, 'available' => ['push']]);

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->getCookies())->toBe([]);
});

it('offers SMS and email only with a sealed contact, and never shows it', function () {
    nchContact('sms');

    $response = nchApi('GET')->assertOk();

    expect($response->json('available'))->toBe(['sms', 'push'])
        ->and($response->getContent())->not->toContain('c3ludGhldGlj');
});

it('saves the chosen channels in a fixed order and answers with them', function () {
    nchContact('sms');

    nchApi('PUT', ['channels' => ['push', 'sms']])->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['channels' => ['push', 'sms'], 'discreet' => false, 'available' => ['sms', 'push']]);

    expect(nchApi('GET')->json('channels'))->toBe(['push', 'sms']);
});

it('turns every channel off with an empty list', function () {
    nchApi('PUT', ['channels' => ['push']])->assertOk();

    nchApi('PUT', ['channels' => []])->assertOk()->assertJsonPath('channels', []);
});

it('refuses a channel the case has no contact for', function () {
    nchApi('PUT', ['channels' => ['email']])->assertUnprocessable();

    expect(nchAsOwner('SELECT count(*) FROM messaging.notice_preferences WHERE case_id = ?', [test()->case]))->toBe(0);
});

it('refuses channels it does not know, twice the same, or no list', function (array $data) {
    $errors = array_keys(nchApi('PUT', $data)->assertUnprocessable()->json('errors'));

    expect($errors)->not->toBeEmpty()
        ->each->toStartWith('channels');
})->with([
    'unknown' => [['channels' => ['telegram']]],
    'twice' => [['channels' => ['push', 'push']]],
    'not a list' => [['channels' => 'push']],
    'keyed' => [['channels' => ['a' => 'push']]],
    'missing' => [['discreet' => true]],
]);

it('switches discreet mode on and off, and keeps it when not given', function () {
    nchApi('PUT', ['channels' => ['push'], 'discreet' => true])->assertOk()->assertJsonPath('discreet', true);
    nchApi('PUT', ['channels' => ['push']])->assertOk()->assertJsonPath('discreet', true);
    nchApi('PUT', ['channels' => ['push'], 'discreet' => false])->assertOk()->assertJsonPath('discreet', false);
    nchApi('PUT', ['channels' => ['push'], 'discreet' => null])->assertOk()->assertJsonPath('discreet', false);
});

it('shows discreet mode on for a sensitive case until the citizen chooses', function () {
    nchAsOwner("UPDATE cases.cases SET sensitivity = 'sea_sh' WHERE id = ? RETURNING id", [test()->case]);

    nchApi('GET')->assertOk()->assertJsonPath('discreet', true);
});

it('cancels the queued generic notices when discreet mode goes on', function () {
    nchApi('PUT', ['channels' => ['push']])->assertOk();
    nchAsOwner("SELECT messaging.queue_notice(?::uuid, 'message')", [test()->case]);

    nchApi('PUT', ['channels' => ['push'], 'discreet' => true])->assertOk();

    expect(nchAsOwner('SELECT status FROM messaging.notification_outbox WHERE case_id = ?', [test()->case]))->toBe('cancelled');
});

it('answers 404 alike for no proof, a wrong proof and an unknown case', function () {
    $body = nchApi('GET', proof: '')->assertNotFound()->json();

    expect(nchApi('GET', proof: 'not-a-proof')->assertNotFound()->json())->toBe($body)
        ->and(nchApi('PUT', ['channels' => ['push']], 'not-a-proof')->assertNotFound()->json())->toBe($body);

    test()->case = '01890000-0000-7000-8000-000000000000';
    expect(nchApi('GET')->assertNotFound()->json())->toBe($body);
});

it('takes the choice only from the case it opens', function () {
    $other = $this->postJson('/api/v1/cases', [
        'description' => 'Synthetic second complaint about a road.',
        'description_language' => 'en',
        'pin' => '583921',
    ])->assertCreated();

    nchApi('PUT', ['channels' => ['push']], $other->json('proof'))->assertNotFound();
});
