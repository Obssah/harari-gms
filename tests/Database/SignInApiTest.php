<?php

use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Phone sign-in and the citizen's own sign-ins on /api/v1 (issue #376;
| threat model §5.3, TM-3.3; ASVS V7.5; Q147), answered as the citizen
| database role. Synthetic numbers only.
*/

const SIA_PHONE = '+251911000401';

/** Runs $callback as gms_citizen, rolled back at the end. */
function siaAsCitizen(Closure $callback): mixed
{
    return test()->asRole('gms_citizen', null, $callback);
}

/** The code of $challenge, read as the owner and opened as the sender would. */
function siaCode(string $challenge): string
{
    DB::statement('SET LOCAL ROLE NONE');
    $row = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    return app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];
}

function siaStart(string $phone = SIA_PHONE, string $lang = 'en'): TestResponse
{
    return test()->postJson("/api/v1/sign-in/phone?lang={$lang}", ['phone' => $phone]);
}

function siaVerify(string $challenge, string $code): TestResponse
{
    return test()->postJson('/api/v1/sign-in/phone/verify?lang=en', ['challenge_id' => $challenge, 'code' => $code]);
}

/** Signs in with a right code: the session token. */
function siaSignIn(): string
{
    $challenge = siaStart()->assertAccepted()->json('challenge_id');

    return siaVerify($challenge, siaCode($challenge))->assertOk()->json('session');
}

it('sends a code to any Ethiopian mobile number, in the language asked for', function () {
    [$response, $locale] = siaAsCitizen(function () {
        $response = siaStart('0911 000 401', 'om');
        DB::statement('SET LOCAL ROLE NONE');

        return [$response, DB::scalar('SELECT locale FROM identity.otp_challenges WHERE id = ?', [$response->json('challenge_id')])];
    });

    $response->assertAccepted()
        ->assertHeader('Content-Language', 'om')
        ->assertJsonPath('expires_in', 300)
        ->assertJsonStructure(['challenge_id', 'expires_in']);
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->getCookies())->toBe([])
        ->and($locale)->toBe('om');
});

it('refuses a number that is not an Ethiopian mobile, and a fourth code in an hour', function () {
    siaAsCitizen(function () {
        siaStart('+12025550123')->assertUnprocessable()
            ->assertJsonPath('errors.phone.0', __('api.sign_in.phone', [], 'en'));
        $this->postJson('/api/v1/sign-in/phone', [])->assertUnprocessable()->assertJsonValidationErrors('phone');

        foreach ([1, 2, 3] as $n) {
            siaStart()->assertAccepted();
        }
        siaStart()->assertStatus(429)->assertJsonPath('message', __('api.sign_in.limit', [], 'en'));
    });
});

it('signs in with the right code once, telling of the wrong tries', function () {
    siaAsCitizen(function () {
        $challenge = siaStart()->json('challenge_id');
        $code = siaCode($challenge);
        $wrong = sprintf('%06d', ((int) $code + 1) % 1_000_000);

        siaVerify($challenge, $wrong)->assertUnauthorized()->assertJsonPath('message', __('api.sign_in.wrong_code', [], 'en'));
        siaVerify($challenge, '12345')->assertUnprocessable()->assertJsonPath('errors.code.0', __('api.sign_in.code', [], 'en'));
        siaVerify('not-a-challenge', $code)->assertUnprocessable()->assertJsonValidationErrors('challenge_id');

        $signedIn = siaVerify($challenge, substr($code, 0, 3).' '.substr($code, 3));
        $signedIn->assertOk()->assertJsonPath('failed_tries', 1);
        expect($signedIn->json('session'))->toMatch('/^[0-9a-f]{64}$/')
            ->and($signedIn->json('expires_at'))->toBeString()
            ->and($signedIn->headers->get('Cache-Control'))->toContain('no-store');

        siaVerify($challenge, $code)->assertStatus(410)->assertJsonPath('message', __('api.sign_in.code_ended', [], 'en'));
        siaVerify('01939a5e-0000-7000-8000-000000000000', $code)->assertStatus(410);
    });
});

it('lists the account\'s sign-ins and ends one, with the session as a bearer token', function () {
    siaAsCitizen(function () {
        $first = siaSignIn();
        $second = siaSignIn();

        $list = $this->withToken($first)->getJson('/api/v1/account/sign-ins?lang=en');
        $list->assertOk();
        $rows = $list->json('sign_ins');
        expect($rows)->toHaveCount(2)
            // The most recently used first: the second sign-in.
            ->and(array_column($rows, 'current'))->toBe([false, true])
            ->and(array_keys($rows[0]))->toBe(['id', 'created_at', 'last_used_at', 'expires_at', 'current'])
            ->and($list->headers->get('Cache-Control'))->toContain('no-store');

        $this->withToken($first)->deleteJson("/api/v1/account/sign-ins/{$rows[0]['id']}")->assertNoContent();
        $this->withToken($first)->deleteJson("/api/v1/account/sign-ins/{$rows[0]['id']}?lang=en")
            ->assertNotFound()->assertJsonPath('message', __('api.account.sign_in_not_found', [], 'en'));
        $this->withToken($second)->getJson('/api/v1/account/sign-ins')->assertUnauthorized();
        $this->withToken($first)->deleteJson('/api/v1/account/sign-ins/not-a-uuid')->assertNotFound();
    });
});

it('signs out, and then knows the token no more', function () {
    siaAsCitizen(function () {
        $token = siaSignIn();

        $this->withToken($token)->postJson('/api/v1/sign-out')->assertNoContent();
        $this->withToken($token)->getJson('/api/v1/account/sign-ins?lang=en')
            ->assertUnauthorized()->assertJsonPath('message', __('api.account.signed_out', [], 'en'));
        $this->withToken($token)->postJson('/api/v1/sign-out')->assertUnauthorized();
        $this->postJson('/api/v1/sign-out')->assertUnauthorized();
        $this->getJson('/api/v1/account/sign-ins')->assertUnauthorized();
        $this->withToken('0'.substr($token, 1))->deleteJson('/api/v1/account/sign-ins/01939a5e-0000-7000-8000-000000000000')->assertUnauthorized();
    });
});
