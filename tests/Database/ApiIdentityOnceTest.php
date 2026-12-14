<?php

use App\Http\Middleware\IdempotentCaseWrites;
use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Adding the account's identity to an anonymous case on /api/v1 with an
| Idempotency-Key (operation addIdentity; issue #938; Q274): the answer
| holds the case's new proof, so a try sent again because that answer was
| lost gets the same proof. Answered as the citizen database role.
| Synthetic numbers and text only.
*/

const AIO_PHONE = '+251911000611';
const AIO_RETRY = '7c3e1a92-4b5d-4f6e-8a7b-0c1d2e3f4a5b';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $challenge = $this->postJson('/api/v1/sign-in/phone?lang=en', ['phone' => AIO_PHONE])->assertAccepted()->json('challenge_id');
    DB::statement('RESET ROLE');
    $row = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);
    DB::statement('SET LOCAL ROLE gms_citizen');
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];
    $this->session = $this->postJson('/api/v1/sign-in/phone/verify?lang=en', ['challenge_id' => $challenge, 'code' => $code])->assertOk()->json('session');

    $filed = $this->postJson('/api/v1/cases', [
        'description' => 'Synthetic: the licensing office lost my papers.',
        'description_language' => 'en',
        'pin' => '492107',
    ])->assertCreated();
    $this->case = $filed->json('case_id');
    $this->proof = $filed->json('proof');
});

afterEach(function () {
    DB::rollBack();
});

function aioAdd(?string $key = AIO_RETRY, ?string $session = null): TestResponse
{
    $headers = ['Authorization' => 'Bearer '.($session ?? test()->session)];
    if ($key !== null) {
        $headers[IdempotentCaseWrites::HEADER] = $key;
    }

    return test()->postJson('/api/v1/account/cases/'.test()->case.'/identity', ['proof' => test()->proof], $headers);
}

function aioMode(): string
{
    DB::statement('RESET ROLE');
    try {
        return (string) DB::scalar('SELECT identity_mode FROM cases.cases WHERE id = ?', [test()->case]);
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

it('gives the same new proof to the request sent again with the same key, and it opens the case', function () {
    $first = aioAdd()->assertOk();
    $again = aioAdd()->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    expect($again->json())->toBe($first->json())
        ->and(aioMode())->toBe('identified');
    $this->withToken($again->json('proof'))->getJson('/api/v1/cases/'.$this->case)->assertOk();
});

it('refuses the request sent again without a key, as before', function () {
    aioAdd(null)->assertOk();

    expect(aioAdd(null)->status())->toBeGreaterThanOrEqual(400);
});

it('refuses another request under a key already used', function () {
    aioAdd()->assertOk();

    test()->postJson('/api/v1/account/cases/'.$this->case.'/identity', ['proof' => 'r.other'], [
        'Authorization' => 'Bearer '.$this->session,
        IdempotentCaseWrites::HEADER => AIO_RETRY,
    ])->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key' => __('api.request.idempotency_reused')]);
});

it('keeps no answer when the account is signed out, so the try can be sent again', function () {
    aioAdd(session: 'not-a-session')->assertUnauthorized();
    expect(aioMode())->toBe('anonymous');

    aioAdd()->assertOk();
    expect(aioMode())->toBe('identified');
});
