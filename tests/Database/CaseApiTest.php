<?php

use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Jobs\ScanEvidenceJob;
use App\Ports\EvidenceStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;

/*
| The case operations of /api/v1 (issue #112), answered as the citizen
| database role, with the proof as a bearer token. Synthetic data only.
*/

/** A 2×2 PNG, drawn here rather than kept as an encoded string. */
function caseApiPng(): string
{
    $image = imagecreatetruecolor(2, 2);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

beforeEach(function () {
    Bus::fake([ScanEvidenceJob::class]);
    $this->root = sys_get_temp_dir().'/gms-case-api-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->root));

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
    File::deleteDirectory($this->root);
});

/** A request with the case's proof, or with $proof. */
function caseApi(string $method, string $path, array $data = [], ?string $proof = null): TestResponse
{
    $proof ??= test()->proof;
    $headers = $proof === '' ? [] : ['Authorization' => "Bearer {$proof}"];

    return test()->json($method, '/api/v1/cases/'.test()->case.$path, $data, $headers);
}

/** Moves the case on as the owner, as staff would, then back to gms_citizen. */
function caseApiForce(array $columns): void
{
    DB::statement('RESET ROLE');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = {$columns[$c]}", array_keys($columns)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [test()->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::statement('SET LOCAL ROLE gms_citizen');
}

/** The local date of the case's resolution deadline, read as the owner. */
function caseApiDueDate(): string
{
    DB::statement('RESET ROLE');
    $due = (string) DB::scalar(
        "SELECT to_char(due_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD') FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'",
        [test()->case],
    );
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $due;
}

it('shows the public stage of the case, never cached', function () {
    $response = caseApi('GET', '?lang=om')
        ->assertOk()
        ->assertHeader('Content-Language', 'om')
        ->assertJsonPath('public_stage', 'received')
        ->assertJsonPath('public_note', null)
        ->assertJsonPath('closure_reason', null);

    expect(array_keys($response->json()))->toBe(['reference', 'public_stage', 'public_note', 'closure_reason', 'stage_since', 'expected_by', 'interim_reply', 'appeal_decision', 'resolution', 'early_closure', 'named_office'])
        ->and($response->json('stage_since'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/')
        ->and($response->json('expected_by'))->toBe(caseApiDueDate())
        ->and($response->json('interim_reply'))->toBeNull()
        ->and($response->json('appeal_decision'))->toBeNull()
        ->and($response->json('resolution'))->toBeNull()
        ->and($response->json('early_closure'))->toBeNull()
        ->and($response->json('named_office'))->toBeNull()
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->getCookies())->toBe([]);
});

it('answers 404 alike without a proof, with a wrong one, and for another case', function () {
    $other = test()->postJson('/api/v1/cases', [
        'description' => 'Another synthetic complaint.', 'description_language' => 'am', 'pin' => '777123',
    ])->json('proof');

    $answers = [
        caseApi('GET', '', proof: ''),
        caseApi('GET', '', proof: 'not-a-proof'),
        caseApi('GET', '', proof: $other),
        caseApi('POST', '/withdraw', proof: $other),
        test()->getJson('/api/v1/cases/00000000-0000-7000-8000-000000000000', ['Authorization' => 'Bearer '.test()->proof]),
    ];

    foreach ($answers as $answer) {
        $answer->assertNotFound();
        expect($answer->json())->toBe($answers[0]->json());
    }

    test()->getJson('/api/v1/cases/not-a-uuid', ['Authorization' => 'Bearer '.test()->proof])->assertNotFound();
});

it('withdraws the case once, then answers 409', function () {
    caseApi('POST', '/withdraw')->assertNoContent()->assertHeader('Cache-Control', 'no-store, private');
    caseApi('GET', '')->assertJsonPath('public_stage', 'closed')->assertJsonPath('closure_reason', 'withdrawn')
        ->assertJsonPath('expected_by', null);
    caseApi('POST', '/withdraw?lang=en')->assertStatus(409)->assertJsonPath('message', __('api.case.not_now', [], 'en'));
});

it('rates a decision: a good score closes the case', function () {
    caseApiForce(['state' => "'resolved'"]);

    caseApi('POST', '/rating', ['score' => 4, 'comment' => 'Thank you.'])->assertOk()->assertExactJson(['appeal_unlocked' => false]);
    caseApi('GET', '')->assertJsonPath('public_stage', 'closed');
});

it('unlocks and lodges one appeal after a Poor rating', function () {
    caseApiForce(['state' => "'resolved'"]);

    caseApi('POST', '/rating', ['score' => 2])->assertOk()->assertExactJson(['appeal_unlocked' => true]);
    caseApi('POST', '/appeal', ['grounds_code' => 'unfair', 'grounds' => 'Synthetic: the permit dates were ignored.', 'grounds_language' => 'en'])
        ->assertNoContent();
    caseApi('GET', '')->assertJsonPath('public_stage', 'appeal')->assertJsonPath('expected_by', null);
    caseApi('POST', '/appeal', ['grounds_code' => 'unfair'])->assertStatus(409);
});

it('refuses a rating or an appeal the case does not allow yet', function () {
    caseApi('POST', '/rating', ['score' => 4])->assertStatus(409);
    caseApi('POST', '/appeal', ['grounds_code' => 'unfair'])->assertStatus(409);
});

it('validates ratings and appeals', function (string $path, array $body, string $field) {
    caseApi('POST', $path, $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'no score' => ['/rating', [], 'score'],
    'a score of 6' => ['/rating', ['score' => 6], 'score'],
    'a long comment' => ['/rating', ['score' => 3, 'comment' => str_repeat('a', 2001)], 'comment'],
    'unknown grounds' => ['/appeal', ['grounds_code' => 'other'], 'grounds_code'],
    'an unknown language' => ['/appeal', ['grounds_code' => 'unfair', 'grounds' => 'x', 'grounds_language' => 'xx'], 'grounds_language'],
]);

describe('evidence', function () {
    function caseApiUpload(UploadedFile $file, array $extra = []): TestResponse
    {
        // Symfony's test requests send Accept-Language: en-us.
        return test()->call('POST', '/api/v1/cases/'.test()->case.'/evidence', $extra, [], ['file' => $file], [
            'HTTP_AUTHORIZATION' => 'Bearer '.test()->proof,
            'HTTP_ACCEPT' => 'application/json',
        ]);
    }

    it('takes a file into quarantine and queues its scan', function () {
        $response = caseApiUpload(UploadedFile::fake()->createWithContent('notice.png', caseApiPng()))
            ->assertCreated()
            ->assertJsonStructure(['evidence_id']);

        DB::statement('RESET ROLE');
        expect(DB::scalar('SELECT mime_type FROM evidence.evidence_items WHERE id = ?', [$response->json('evidence_id')]))->toBe('image/png');
        DB::statement('SET LOCAL ROLE gms_citizen');
        Bus::assertDispatched(ScanEvidenceJob::class);
    });

    it('answers 413 for a file over 5 MB', function () {
        caseApiUpload(UploadedFile::fake()->create('large.pdf', 5 * 1024 + 1))
            ->assertStatus(413)
            ->assertJsonPath('message', __('api.evidence.too_large', [], 'en'));
    });

    it('answers 422 for a file type that is not accepted', function () {
        caseApiUpload(UploadedFile::fake()->createWithContent('run.exe', "MZ\x90\x00synthetic"))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');
    });

    it('answers 422 for a kind a citizen cannot send', function () {
        caseApiUpload(UploadedFile::fake()->createWithContent('notice.png', caseApiPng()), ['kind' => 'paper_scan'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('kind');
    });

    it('answers 409 once the case holds the most files', function () {
        for ($i = 0; $i < 3; $i++) {
            caseApiUpload(UploadedFile::fake()->createWithContent("notice-{$i}.png", caseApiPng()))->assertCreated();
        }

        caseApiUpload(UploadedFile::fake()->createWithContent('notice-4.png', caseApiPng()))
            ->assertStatus(409)
            ->assertJsonPath('message', __('api.evidence.too_many', [], 'en'));
    });

    it('answers 404 without the proof', function () {
        test()->call('POST', '/api/v1/cases/'.test()->case.'/evidence', [], [], [
            'file' => UploadedFile::fake()->createWithContent('notice.png', caseApiPng()),
        ], ['HTTP_ACCEPT' => 'application/json'])->assertNotFound();
    });
});
