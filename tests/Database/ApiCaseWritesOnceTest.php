<?php

use App\Http\Middleware\IdempotentCaseWrites;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The API's writes on a filer's case with an Idempotency-Key (B07; issue
| #936; Q273): a message, a withdrawal or another write sent again, because
| its answer was lost, takes effect once and gets the same answer. Answered
| as the citizen database role; counted as the owner. Synthetic data.
*/

const ACW_RETRY = '2b7e9c41-5d3a-4e8f-a1b6-c9d0e2f3a4b5';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases', [
        'description' => 'Synthetic: the land office has not answered for six weeks.',
        'description_language' => 'en',
        'pin' => '492107',
    ])->assertCreated();

    $this->case = $filed->json('case_id');
    $this->proof = $filed->json('proof');
});

afterEach(function () {
    DB::rollBack();
});

/** @param array<string, mixed> $data */
function acwWrite(string $path, array $data = [], ?string $key = ACW_RETRY, ?string $proof = null, ?string $case = null): TestResponse
{
    $headers = ['Authorization' => 'Bearer '.($proof ?? test()->proof)];
    if ($key !== null) {
        $headers[IdempotentCaseWrites::HEADER] = $key;
    }

    return test()->postJson('/api/v1/cases/'.($case ?? test()->case).'/'.$path, $data, $headers);
}

function acwMessages(): int
{
    DB::statement('RESET ROLE');
    try {
        return (int) DB::scalar(
            "SELECT count(*) FROM messaging.messages m JOIN messaging.threads t ON t.id = m.thread_id WHERE t.case_id = ? AND m.author_kind = 'citizen'",
            [test()->case],
        );
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

it('posts a message sent again with the same key once, with the same answer', function () {
    $first = acwWrite('messages', ['body' => 'Synthetic: any news on my case?'])->assertCreated();
    $again = acwWrite('messages', ['body' => 'Synthetic: any news on my case?'])->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private');

    expect(acwMessages())->toBe(1)
        ->and($again->json())->toBe($first->json());
});

it('posts each message under its own key, and as before without a key', function () {
    acwWrite('messages', ['body' => 'Synthetic: one.'], 'aaaaaaaaaaaaaaaa')->assertCreated();
    acwWrite('messages', ['body' => 'Synthetic: two.'], 'bbbbbbbbbbbbbbbb')->assertCreated();
    acwWrite('messages', ['body' => 'Synthetic: three.'], null)->assertCreated();
    acwWrite('messages', ['body' => 'Synthetic: three.'], null)->assertCreated();

    expect(acwMessages())->toBe(4);
});

it('refuses another request under a key already used, and posts nothing', function () {
    acwWrite('messages', ['body' => 'Synthetic: first.'])->assertCreated();

    acwWrite('messages', ['body' => 'Synthetic: something else.'])->assertUnprocessable()
        ->assertJsonValidationErrors(['idempotency_key' => __('api.request.idempotency_reused')]);
    acwWrite('withdraw')->assertUnprocessable()
        ->assertJsonValidationErrors(['idempotency_key' => __('api.request.idempotency_reused')]);

    expect(acwMessages())->toBe(1);
});

it('keeps one proof\'s keys apart from another\'s', function () {
    $other = $this->postJson('/api/v1/cases', [
        'description' => 'Synthetic: the water office cut my line without notice.',
        'description_language' => 'en',
        'pin' => '730581',
    ])->assertCreated();

    acwWrite('messages', ['body' => 'Synthetic: first.'])->assertCreated();
    acwWrite('messages', ['body' => 'Synthetic: first.'], proof: $other->json('proof'), case: $other->json('case_id'))
        ->assertCreated();
});

it('withdraws once when the withdrawal is sent again with the same key', function () {
    $first = acwWrite('withdraw', ['reason' => 'Synthetic: solved another way.']);
    expect($first->status())->toBeLessThan(300);

    acwWrite('withdraw', ['reason' => 'Synthetic: solved another way.'])->assertStatus($first->status());

    // Without the key, a second withdrawal is refused: the case is closed.
    expect(acwWrite('withdraw', ['reason' => 'Synthetic: solved another way.'], null)->status())->toBeGreaterThanOrEqual(400);
});

it('keeps no answer for a refused request, so it can be sent again', function () {
    acwWrite('messages', ['body' => ''])->assertUnprocessable();

    acwWrite('messages', ['body' => 'Synthetic: fixed.'])->assertCreated();
    expect(acwMessages())->toBe(1);
});

it('refuses a key of the wrong shape before writing', function (string $key) {
    acwWrite('messages', ['body' => 'Synthetic: hello.'], $key)->assertUnprocessable()
        ->assertJsonValidationErrors(['idempotency_key' => __('api.filing.idempotency_key')]);

    expect(acwMessages())->toBe(0);
})->with([
    'too short' => ['abc'],
    'too long' => [str_repeat('a', 65)],
    'a space' => ['aaaaaaaa aaaaaaaa'],
]);

it('says still running while the first try holds the key, and posts nothing', function () {
    config(['gms.sent_once_wait_seconds' => 1]);
    $scope = 'api-case-write:'.hash('sha256', $this->proof);
    $held = Cache::lock('sent-once:lock:'.$scope.':'.hash('sha256', ACW_RETRY), 60);
    expect($held->get())->toBeTrue();

    try {
        acwWrite('messages', ['body' => 'Synthetic: hello.'])->assertStatus(409)
            ->assertJson(['message' => __('api.request.still_running')]);
    } finally {
        $held->release();
    }

    expect(acwMessages())->toBe(0);
});

it('leaves reading the case alone, and the filing to its own key', function () {
    test()->getJson('/api/v1/cases/'.$this->case, [
        'Authorization' => 'Bearer '.$this->proof,
        IdempotentCaseWrites::HEADER => 'bad',
    ])->assertOk();
});
