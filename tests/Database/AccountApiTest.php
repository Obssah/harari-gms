<?php

use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| An account with a password on /api/v1 (ADR-0046; issue #1145; threat
| model §14, §16, §20, §23): a new account, sign-in with the password,
| the account's email address and its code, another password, and a
| forgotten one. Answered as the citizen database role. Synthetic people
| only; every test is rolled back.
*/

const AAP_PHONE = '+251911000861';
const AAP_EMAIL = 'filer.app@example.invalid';
const AAP_MASKED = 'f•••@example.invalid';
const AAP_NEW_EMAIL = 'moved.app@example.invalid';
const AAP_WORDS = 'four synthetic app words';
const AAP_NEW_WORDS = 'another set of app words';
const AAP_NOT_WORDS = 'not the right app words';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as the owner, then goes back to gms_citizen. */
function aapAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** A new account on the API, with an address unless $changed says otherwise. */
function aapRegister(array $changed = []): TestResponse
{
    return test()->postJson('/api/v1/account?lang=en', $changed + ['name' => 'Synthetic Filer', 'phone' => '0911 000 861', 'email' => AAP_EMAIL, 'password' => AAP_WORDS]);
}

function aapSignIn(string $login = AAP_PHONE, string $words = AAP_WORDS): TestResponse
{
    return test()->postJson('/api/v1/sign-in/password?lang=en', ['login' => $login, 'password' => $words]);
}

/** A request of the signed-in account. */
function aapAs(string $session, string $method, string $path, array $body = []): TestResponse
{
    return test()->json($method, "/api/v1/{$path}?lang=en", $body, ['Authorization' => 'Bearer '.$session]);
}

/** The code of a mail, opened before it is sent, as the sender would. */
function aapCode(string $mail): string
{
    $row = aapAsOwner(fn (): object => DB::selectOne('SELECT * FROM identity.account_mails WHERE id = ?', [$mail]));

    return app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.account_mails')['code_enc'];
}

/** A code that is not the right one. */
function aapWrong(string $code): string
{
    return sprintf('%06d', ((int) $code + 1) % 1_000_000);
}

/** An account whose address is confirmed: its session token. */
function aapConfirmed(): string
{
    $made = aapRegister()->assertCreated();
    $mail = $made->json('email_confirmation.confirmation_id');
    aapAs($made->json('session'), 'POST', 'account/email/confirm', ['confirmation_id' => $mail, 'code' => aapCode($mail)])->assertOk();

    return $made->json('session');
}

function aapPauseEmail(): void
{
    aapAsOwner(fn () => DB::update("UPDATE config.channel_settings SET paused = true WHERE channel = 'email'"));
}

it('makes an account with a name, a number and a password, signed in at once', function () {
    $made = aapRegister(['email' => null]);

    $made->assertCreated()
        ->assertJsonStructure(['session', 'expires_at', 'email_confirmation'])
        ->assertJsonPath('email_confirmation', null);
    expect($made->json('session'))->toMatch('/^[0-9a-f]{64}$/')
        ->and($made->headers->get('Cache-Control'))->toContain('no-store')
        ->and($made->headers->getCookies())->toBe([])
        ->and((string) $made->getContent())->not->toContain(AAP_WORDS)
        ->and((string) $made->getContent())->not->toContain('911000861');

    $session = $made->json('session');
    aapAs($session, 'GET', 'account/sign-ins')->assertOk()->assertJsonCount(1, 'sign_ins');
    aapAs($session, 'GET', 'account/name')->assertOk()->assertJsonPath('name', 'Synthetic Filer');
    aapAs($session, 'GET', 'account/password')->assertOk()->assertExactJson(['has_password' => true]);
    aapAs($session, 'GET', 'account/email')->assertOk()->assertExactJson(['email' => null, 'confirmed' => false]);
});

it('sends a code to the address given at sign-up, and confirms it with the right code only', function () {
    $made = aapRegister()->assertCreated()->assertJsonPath('email_confirmation.expires_in', 900);
    $session = $made->json('session');
    $mail = $made->json('email_confirmation.confirmation_id');
    $code = aapCode($mail);

    expect((string) $made->getContent())->not->toContain(AAP_EMAIL);
    aapAs($session, 'GET', 'account/email')->assertOk()->assertExactJson(['email' => AAP_MASKED, 'confirmed' => false]);

    aapAs($session, 'POST', 'account/email/confirm', ['confirmation_id' => $mail, 'code' => aapWrong($code)])
        ->assertForbidden()->assertJsonPath('message', __('account.email.wrong', [], 'en'));
    aapAs($session, 'POST', 'account/email/confirm', ['confirmation_id' => $mail, 'code' => '12345'])
        ->assertUnprocessable()->assertJsonPath('errors.code.0', __('api.sign_in.code', [], 'en'));

    aapAs($session, 'POST', 'account/email/confirm', ['confirmation_id' => $mail, 'code' => substr($code, 0, 3).' '.substr($code, 3)])
        ->assertOk()->assertExactJson(['confirmed' => true]);
    aapAs($session, 'GET', 'account/email')->assertOk()->assertExactJson(['email' => AAP_MASKED, 'confirmed' => true]);

    // A used code is over, and a confirmed address has nothing left to confirm.
    aapAs($session, 'POST', 'account/email/confirm', ['confirmation_id' => $mail, 'code' => $code])
        ->assertStatus(410)->assertJsonPath('message', __('account.email.ended', [], 'en'));
    aapAs($session, 'POST', 'account/email/code')
        ->assertStatus(409)->assertJsonPath('message', __('api.account.email_nothing', [], 'en'));
});

it('sends a new code when the citizen asks, and none while email is paused', function () {
    $session = aapRegister()->assertCreated()->json('session');

    $again = aapAs($session, 'POST', 'account/email/code')->assertAccepted()->assertJsonPath('expires_in', 900);
    expect($again->headers->get('Cache-Control'))->toContain('no-store');
    aapAs($session, 'POST', 'account/email/confirm', ['confirmation_id' => $again->json('confirmation_id'), 'code' => aapCode($again->json('confirmation_id'))])
        ->assertOk();

    aapPauseEmail();
    aapAs($session, 'PUT', 'account/email', ['email' => AAP_NEW_EMAIL, 'current_password' => AAP_WORDS])
        ->assertOk()->assertJsonPath('email_confirmation', null);
    aapAs($session, 'POST', 'account/email/code')
        ->assertStatus(503)->assertJsonPath('message', __('account.email.off', [], 'en'));
});

it('makes the account while email is paused, with no code on its way', function () {
    aapPauseEmail();

    $made = aapRegister()->assertCreated()->assertJsonPath('email_confirmation', null);

    aapAs($made->json('session'), 'GET', 'account/email')->assertOk()->assertExactJson(['email' => AAP_MASKED, 'confirmed' => false]);
});

it('refuses a number that has an account, and anything that cannot be used, with nothing typed sent back', function () {
    aapRegister()->assertCreated();

    $taken = aapRegister(['email' => null, 'password' => AAP_NEW_WORDS]);
    $taken->assertStatus(409)->assertJsonPath('message', __('account.create.taken', [], 'en'));
    expect((string) $taken->getContent())->not->toContain('911000861');

    aapRegister(['phone' => '+12025550123'])->assertUnprocessable()->assertJsonPath('errors.phone.0', __('api.sign_in.phone', [], 'en'));
    aapRegister(['phone' => '0911 000 862', 'email' => 'not an address'])->assertUnprocessable()
        ->assertJsonPath('errors.email.0', __('account.create.email_invalid', [], 'en'));
    aapRegister(['phone' => '0911 000 862', 'password' => 'short'])->assertUnprocessable()
        ->assertJsonPath('errors.password.0', __('account.create.password_length', [], 'en'));
    aapRegister(['phone' => '0911 000 862', 'password' => str_repeat('a b', 43)])->assertUnprocessable()
        ->assertJsonPath('errors.password.0', __('account.create.password_length', [], 'en'));
    aapRegister(['phone' => '0911 000 862', 'name' => str_repeat('n', 101)])->assertUnprocessable()
        ->assertJsonPath('errors.name.0', __('account.details.name_invalid', [], 'en'));
    aapRegister(['phone' => '0911 000 862', 'name' => ''])->assertUnprocessable()->assertJsonValidationErrorFor('name');

    // None of the refused ones made an account.
    aapSignIn('+251911000862')->assertUnauthorized();
});

it('signs in with the number and the password, telling of the wrong tries', function () {
    aapRegister(['email' => null])->assertCreated();

    $wrong = aapSignIn(AAP_PHONE, AAP_NOT_WORDS)->assertUnauthorized()->assertJsonPath('message', __('account.sign_in.wrong_password', [], 'en'));
    $unknown = aapSignIn('+251911000899')->assertUnauthorized();

    expect($unknown->getContent())->toBe($wrong->getContent())
        ->and($wrong->headers->get('Cache-Control'))->toContain('no-store');

    // Text that is not a mobile number is refused for its form, before anything is looked up (ADR-0050; issue #1254).
    aapSignIn('nobody at all')->assertUnprocessable()->assertJsonPath('errors.login.0', __('api.sign_in.phone', [], 'en'));

    $signedIn = aapSignIn('0911 000 861');
    $signedIn->assertOk()->assertJsonStructure(['session', 'expires_at', 'failed_tries'])->assertJsonPath('failed_tries', 1);
    expect($signedIn->json('session'))->toMatch('/^[0-9a-f]{64}$/')
        ->and($signedIn->headers->get('Cache-Control'))->toContain('no-store')
        ->and($signedIn->headers->getCookies())->toBe([]);
    aapAs($signedIn->json('session'), 'GET', 'account/sign-ins')->assertOk()->assertJsonCount(2, 'sign_ins');
});

it('signs in with the mobile number only: an email address, even a confirmed one, is refused (ADR-0050; issue #1254)', function () {
    $made = aapRegister()->assertCreated();
    $mail = $made->json('email_confirmation.confirmation_id');
    aapAs($made->json('session'), 'POST', 'account/email/confirm', ['confirmation_id' => $mail, 'code' => aapCode($mail)])->assertOk();

    foreach ([AAP_EMAIL, 'Filer.App@EXAMPLE.invalid'] as $address) {
        $refused = aapSignIn($address)->assertUnprocessable()->assertJsonPath('errors.login.0', __('api.sign_in.phone', [], 'en'));
        expect((string) $refused->getContent())->not->toContain('example.invalid');
    }
    foreach (['0911000861', '911 000 861', '+251 911 000 861'] as $typed) {
        aapSignIn($typed)->assertOk();
    }
});

it('pauses sign-in for the account after five wrong passwords', function () {
    aapRegister(['email' => null])->assertCreated();

    foreach (range(1, 5) as $try) {
        aapSignIn(AAP_PHONE, AAP_NOT_WORDS)->assertUnauthorized();
    }

    // The right password gets the same answer while the account waits.
    aapSignIn()->assertUnauthorized()->assertJsonPath('message', __('account.sign_in.wrong_password', [], 'en'));
});

it('changes the password after the current one, and ends every sign-in', function () {
    $session = aapRegister(['email' => null])->assertCreated()->json('session');

    aapAs($session, 'PUT', 'account/password', ['current_password' => AAP_NOT_WORDS, 'password' => AAP_NEW_WORDS])
        ->assertForbidden()->assertJsonPath('message', __('account.password.wrong', [], 'en'));
    aapAs($session, 'PUT', 'account/password', ['password' => AAP_NEW_WORDS])->assertForbidden();
    aapAs($session, 'PUT', 'account/password', ['current_password' => AAP_WORDS, 'password' => AAP_WORDS])
        ->assertUnprocessable()->assertJsonPath('errors.password.0', __('account.password.same', [], 'en'));
    aapAs($session, 'PUT', 'account/password', ['current_password' => AAP_WORDS, 'password' => 'short'])
        ->assertUnprocessable()->assertJsonPath('errors.password.0', __('account.create.password_length', [], 'en'));

    $changed = aapAs($session, 'PUT', 'account/password', ['current_password' => AAP_WORDS, 'password' => AAP_NEW_WORDS]);
    $changed->assertNoContent();

    aapAs($session, 'GET', 'account/password')->assertUnauthorized();
    aapSignIn(AAP_PHONE, AAP_WORDS)->assertUnauthorized();
    aapSignIn(AAP_PHONE, AAP_NEW_WORDS)->assertOk();
});

it('pauses the account at the fifth wrong current password', function () {
    $session = aapRegister(['email' => null])->assertCreated()->json('session');

    foreach (range(1, 5) as $try) {
        aapAs($session, 'PUT', 'account/password', ['current_password' => AAP_NOT_WORDS, 'password' => AAP_NEW_WORDS])->assertForbidden();
    }

    aapAs($session, 'PUT', 'account/password', ['current_password' => AAP_WORDS, 'password' => AAP_NEW_WORDS])
        ->assertStatus(429)->assertJsonPath('message', __('account.password.paused', [], 'en'));
    aapAs($session, 'PUT', 'account/email', ['email' => AAP_NEW_EMAIL, 'current_password' => AAP_WORDS])
        ->assertStatus(429)->assertJsonPath('message', __('account.password.paused', [], 'en'));
});

it('gives the account another address, not confirmed, after the current password', function () {
    $session = aapConfirmed();

    aapAs($session, 'PUT', 'account/email', ['email' => AAP_NEW_EMAIL, 'current_password' => AAP_NOT_WORDS])
        ->assertForbidden()->assertJsonPath('message', __('account.password.wrong', [], 'en'));
    aapAs($session, 'PUT', 'account/email', ['email' => 'not an address', 'current_password' => AAP_WORDS])
        ->assertUnprocessable()->assertJsonPath('errors.email.0', __('account.email.invalid', [], 'en'));
    aapAs($session, 'PUT', 'account/email', ['email' => AAP_EMAIL, 'current_password' => AAP_WORDS])
        ->assertStatus(409)->assertJsonPath('message', __('account.email.same', [], 'en'));
    aapAs($session, 'GET', 'account/email')->assertExactJson(['email' => AAP_MASKED, 'confirmed' => true]);

    $set = aapAs($session, 'PUT', 'account/email', ['email' => AAP_NEW_EMAIL, 'current_password' => AAP_WORDS]);
    $set->assertOk()
        ->assertJsonPath('email', 'm•••@example.invalid')
        ->assertJsonPath('confirmed', false)
        ->assertJsonPath('email_confirmation.expires_in', 900);
    expect((string) $set->getContent())->not->toContain(AAP_NEW_EMAIL)
        ->and($set->headers->get('Cache-Control'))->toContain('no-store');

    // The new address is confirmed only once its own code is typed; it never signs in (ADR-0050; issue #1254).
    aapAs($session, 'GET', 'account/email')->assertExactJson(['email' => 'm•••@example.invalid', 'confirmed' => false]);
    $mail = $set->json('email_confirmation.confirmation_id');
    aapAs($session, 'POST', 'account/email/confirm', ['confirmation_id' => $mail, 'code' => aapCode($mail)])->assertOk();
    aapAs($session, 'GET', 'account/email')->assertExactJson(['email' => 'm•••@example.invalid', 'confirmed' => true]);
    aapSignIn(AAP_NEW_EMAIL)->assertUnprocessable();
    aapSignIn()->assertOk();
});

it('removes the address, and removing it again changes nothing', function () {
    $session = aapConfirmed();

    aapAs($session, 'PUT', 'account/email', ['email' => null])->assertForbidden();
    aapAs($session, 'PUT', 'account/email', ['email' => null, 'current_password' => AAP_WORDS])
        ->assertOk()->assertExactJson(['email' => null, 'confirmed' => false, 'email_confirmation' => null]);
    aapAs($session, 'PUT', 'account/email', ['email' => '', 'current_password' => AAP_WORDS])
        ->assertOk()->assertExactJson(['email' => null, 'confirmed' => false, 'email_confirmation' => null]);

    aapAs($session, 'GET', 'account/email')->assertExactJson(['email' => null, 'confirmed' => false]);
    aapSignIn()->assertOk();
});

it('resets a forgotten password with the code from the email, and ends every sign-in', function () {
    $session = aapConfirmed();

    $start = test()->postJson('/api/v1/password-reset?lang=en', ['login' => '0911 000 861']);
    $start->assertAccepted()->assertJsonStructure(['reset_id', 'expires_in'])->assertJsonPath('expires_in', 900);
    expect($start->headers->get('Cache-Control'))->toContain('no-store');
    $reset = $start->json('reset_id');
    $code = aapCode($reset);

    $finish = fn (string $typed, string $words = AAP_NEW_WORDS): TestResponse => test()->postJson('/api/v1/password-reset/finish?lang=en', ['reset_id' => $reset, 'code' => $typed, 'password' => $words]);

    $finish(aapWrong($code))->assertUnauthorized()->assertJsonPath('message', __('account.reset.wrong', [], 'en'));
    $finish('12345')->assertUnprocessable()->assertJsonPath('errors.code.0', __('api.sign_in.code', [], 'en'));
    $finish($code, 'short')->assertUnprocessable()->assertJsonPath('errors.password.0', __('account.create.password_length', [], 'en'));
    aapSignIn()->assertOk();

    $finish($code)->assertNoContent();

    aapAs($session, 'GET', 'account/email')->assertUnauthorized();
    aapSignIn(AAP_PHONE, AAP_WORDS)->assertUnauthorized();
    aapSignIn(AAP_PHONE, AAP_NEW_WORDS)->assertOk();
    // A code works once.
    $finish($code, AAP_WORDS)->assertUnauthorized();
});

it('answers a reset the same for an account that cannot get a code and for nobody', function () {
    aapRegister()->assertCreated();

    $start = fn (string $login): TestResponse => test()->postJson('/api/v1/password-reset?lang=en', ['login' => $login]);
    $unconfirmed = $start(AAP_PHONE)->assertAccepted();
    $nobody = $start('+251911000899')->assertAccepted();
    // An address, or any text that is not a mobile number, is refused for its form (ADR-0050; issue #1254).
    $start(AAP_EMAIL)->assertUnprocessable()->assertJsonPath('errors.login.0', __('api.sign_in.phone', [], 'en'));
    $start('nobody at all')->assertUnprocessable();

    expect(array_keys($unconfirmed->json()))->toBe(array_keys($nobody->json()))
        ->and(aapAsOwner(fn (): int => (int) DB::scalar("SELECT count(*) FROM identity.account_mails WHERE purpose = 'reset'")))->toBe(0);

    test()->postJson('/api/v1/password-reset/finish?lang=en', ['reset_id' => $unconfirmed->json('reset_id'), 'code' => '123456', 'password' => AAP_NEW_WORDS])
        ->assertUnauthorized()->assertJsonPath('message', __('account.reset.wrong', [], 'en'));
    aapSignIn()->assertOk();
});

it('starts no reset while email is paused', function () {
    aapConfirmed();
    aapPauseEmail();

    test()->postJson('/api/v1/password-reset?lang=en', ['login' => AAP_PHONE])
        ->assertStatus(503)->assertJsonPath('message', __('account.forgot.email_off', [], 'en'));
});

it('answers 401 without a session, with an unknown one and with an ended one', function (string $method, string $path, array $body) {
    $session = aapRegister()->assertCreated()->json('session');
    aapAs($session, 'POST', 'sign-out')->assertNoContent();

    foreach (['', str_repeat('0', 64), $session] as $token) {
        $headers = $token === '' ? [] : ['Authorization' => 'Bearer '.$token];
        test()->json($method, "/api/v1/{$path}?lang=en", $body, $headers)
            ->assertUnauthorized()->assertJsonPath('message', __('api.account.signed_out', [], 'en'));
    }
})->with([
    'showAccountEmail' => ['GET', 'account/email', []],
    'setAccountEmail' => ['PUT', 'account/email', ['email' => AAP_NEW_EMAIL, 'current_password' => AAP_WORDS]],
    'sendEmailCode' => ['POST', 'account/email/code', []],
    'confirmAccountEmail' => ['POST', 'account/email/confirm', ['confirmation_id' => '01939a5e-0000-7000-8000-000000000000', 'code' => '123456']],
    'showAccountPassword' => ['GET', 'account/password', []],
    'changeAccountPassword' => ['PUT', 'account/password', ['current_password' => AAP_WORDS, 'password' => AAP_NEW_WORDS]],
]);

it('answers in the language asked for', function () {
    aapRegister(['email' => null])->assertCreated();

    test()->postJson('/api/v1/sign-in/password?lang=am', ['login' => AAP_PHONE, 'password' => AAP_NOT_WORDS])
        ->assertUnauthorized()
        ->assertHeader('Content-Language', 'am')
        ->assertJsonPath('message', __('account.sign_in.wrong_password', [], 'am'));
});

it('holds the open steps to the sign-in limit and its proof-of-work check', function (string $name, bool $checked) {
    $middleware = app('router')->getRoutes()->getByName($name)?->gatherMiddleware() ?? [];

    expect($middleware)->toContain('throttle:citizen-sign-in')
        ->and(in_array('App\Http\Middleware\RequireProofOfWork:sign-in', $middleware, true))->toBe($checked);
})->with([
    ['api.v1.account.register', true],
    ['api.v1.sign-in.password', true],
    ['api.v1.password-reset.start', true],
    ['api.v1.password-reset.finish', false],
    ['api.v1.account.email', false],
    ['api.v1.account.email.set', false],
    ['api.v1.account.email.code', false],
    ['api.v1.account.email.confirm', false],
    ['api.v1.account.password', false],
    ['api.v1.account.password.set', false],
]);
