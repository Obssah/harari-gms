<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The API's filing with an Idempotency-Key (operation fileCase; issue
| #932; Q271): the same filing sent again, because its answer was lost,
| gets the same answer and files nothing; another filing under the same
| key is refused; without the header the filing works as before. Answered
| as the citizen database role; cases counted as the owner. Synthetic data.
*/

const AIK_RETRY = '6f1c2b8e-3d4a-4f5b-9c7d-1e2f3a4b5c6d';

/** @var array<string, string> */
const AIK_FILING = [
    'description' => 'Synthetic: the market office kept my licence for two months.',
    'description_language' => 'en',
    'pin' => '492107',
];

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

function aikCases(): int
{
    DB::statement('RESET ROLE');
    try {
        return (int) DB::scalar('SELECT count(*) FROM cases.cases');
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** @param array<string, mixed> $filing */
function aikFile(array $filing = AIK_FILING, ?string $key = AIK_RETRY): TestResponse
{
    return test()->postJson('/api/v1/cases', $filing, $key === null ? [] : ['Idempotency-Key' => $key]);
}

it('gives the same answer to the same filing sent again with the same key, and files once', function () {
    $before = aikCases();

    $first = aikFile()->assertCreated();
    $again = aikFile()->assertCreated()->assertHeader('Cache-Control', 'no-store, private');

    expect(aikCases())->toBe($before + 1)
        ->and($again->json())->toBe($first->json());
});

it('tells the same filing apart from its key order', function () {
    $first = aikFile()->assertCreated();
    $again = aikFile(array_reverse(AIK_FILING, true))->assertCreated();

    expect($again->json('case_id'))->toBe($first->json('case_id'));
});

it('refuses another filing under a key already used, and files nothing', function (array $change) {
    aikFile()->assertCreated();
    $count = aikCases();

    aikFile($change + AIK_FILING)->assertUnprocessable()
        ->assertJsonValidationErrors(['idempotency_key' => __('api.filing.idempotency_reused')]);

    expect(aikCases())->toBe($count);
})->with([
    'another text' => [['description' => 'Synthetic: a different grievance about the water office.']],
    'another PIN' => [['pin' => '730581']],
    'urgent' => [['is_urgent' => true]],
]);

it('files each filing once under its own key, and as before without a key', function () {
    $before = aikCases();

    $one = aikFile(key: 'aaaaaaaaaaaaaaaa')->assertCreated();
    $two = aikFile(key: 'bbbbbbbbbbbbbbbb')->assertCreated();
    aikFile(key: null)->assertCreated();
    aikFile(key: null)->assertCreated();

    expect(aikCases())->toBe($before + 4)
        ->and($one->json('case_id'))->not->toBe($two->json('case_id'));
});

it('refuses a key of the wrong shape before filing', function (string $key) {
    $before = aikCases();

    aikFile(key: $key)->assertUnprocessable()
        ->assertJsonValidationErrors(['idempotency_key' => __('api.filing.idempotency_key')]);

    expect(aikCases())->toBe($before);
})->with([
    'too short' => ['abc'],
    'too long' => [str_repeat('a', 65)],
    'a space' => ['aaaaaaaa aaaaaaaa'],
    'a slash' => ['aaaaaaaa/aaaaaaaa'],
]);

it('keeps no answer for a filing that was refused, so it can be sent again', function () {
    $before = aikCases();

    // The refused filing aborts its statement; a savepoint keeps the test's transaction usable.
    DB::beginTransaction();
    aikFile(['woreda_id' => '00000000-0000-4000-8000-000000000001'] + AIK_FILING)->assertUnprocessable();
    DB::rollBack();
    expect(Cache::get('sent-once:done:api-filing:'.hash('sha256', AIK_RETRY)))->toBeNull();

    aikFile()->assertCreated();
    expect(aikCases())->toBe($before + 1);
});

it('says still filing while the first try holds the key, and files nothing', function () {
    config(['gms.sent_once_wait_seconds' => 1]);
    $held = Cache::lock('sent-once:lock:api-filing:'.hash('sha256', AIK_RETRY), 60);
    expect($held->get())->toBeTrue();

    $before = aikCases();
    try {
        aikFile()->assertStatus(409)->assertJson(['message' => __('api.filing.still_filing')]);
    } finally {
        $held->release();
    }

    expect(aikCases())->toBe($before);
});

it('keeps the answer encrypted, without the receipt or the PIN in the clear', function () {
    $receipt = aikFile()->assertCreated()->json('receipt');

    $stored = Cache::get('sent-once:done:api-filing:'.hash('sha256', AIK_RETRY));
    expect($stored)->toBeString()
        ->and($stored)->not->toContain($receipt)
        ->and($stored)->not->toContain(AIK_FILING['pin']);
});
