<?php

use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\PasswordSignIn;
use App\Http\Controllers\Citizen\AccountEmailPage;
use App\Http\Controllers\Citizen\CitizenPasswordReset;
use App\Http\Controllers\Citizen\SignedInAccount;
use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| A forgotten password on the citizen site (issue #1135; ADR-0046; threat
| model §18), as the citizen database role: a code to the account's
| confirmed email address, then a new password. The rules are the
| actions' (AccountMailsTest); here, the pages. Synthetic people only;
| every test is rolled back.
*/

const PRP_PHONE = '+251911000821';
const PRP_EMAIL = 'filer.four@example.invalid';
const PRP_WORDS = 'four synthetic reset words';
const PRP_NEW_WORDS = 'another set of reset words';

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
function prpAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** A visitor creates an account on the web, with an address unless $changed says otherwise. */
function prpSignUp(array $changed = []): TestResponse
{
    return test()->post('/en/account/create', $changed + ['name' => 'Synthetic Filer', 'phone' => '0911 000 821', 'email' => PRP_EMAIL, 'password' => PRP_WORDS]);
}

function prpMail(string $mail): ?object
{
    return prpAsOwner(fn (): ?object => DB::selectOne('SELECT * FROM identity.account_mails WHERE id = ?', [$mail]));
}

/** How many reset codes were queued. */
function prpResetMails(): int
{
    return prpAsOwner(fn (): int => DB::scalar("SELECT count(*) FROM identity.account_mails WHERE purpose = 'reset'"));
}

/** The code, opened before it is sent, as the sender would. */
function prpCode(string $mail): string
{
    $row = prpMail($mail);

    return app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.account_mails')['code_enc'];
}

/** An account whose address is confirmed on the web, then signed out. */
function prpConfirmedAndSignedOut(): void
{
    prpSignUp()->assertRedirect(route('citizen.account.email'));
    test()->post('/en/account/email', ['code' => prpCode(session(AccountEmailPage::CONFIRM)['id'])])->assertRedirect(route('citizen.account.details').'#email');
    test()->post('/en/sign-out')->assertRedirect(route('citizen.sign-in'));
}

/** The mail the session holds for the open reset. */
function prpHeld(): string
{
    return session(CitizenPasswordReset::RESET)['id'];
}

it('links the form from the sign-in page, and shows it empty', function () {
    expect((string) $this->get('/en/sign-in')->assertOk()->getContent())
        ->toContain('<a href="'.e(route('citizen.password.forgot')).'" data-account="to-forgot">'.e(__('account.forgot.link', [], 'en')).'</a>');

    $response = $this->get('/en/forgot-password')->assertOk();
    $page = (string) $response->getContent();
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($page)->toContain('<h1>'.e(__('account.forgot.title', [], 'en')).'</h1>')
        ->and($page)->toContain('action="'.e(route('citizen.password.start')).'" data-account="forgot-form"')
        ->and($page)->toMatch('#<span class="phone-prefix" id="forgot-phone-prefix">\+251</span>\s*<input class="phone-input" id="forgot-phone" name="phone" type="tel" required maxlength="20" inputmode="tel" autocomplete="username"#')
        ->and($page)->not->toMatch('#<input class="phone-input"[^>]*value=#')
        ->and($page)->not->toContain('name="login"')
        ->and($page)->toContain('data-account="no-email">'.e(__('account.forgot.no_email', [], 'en')))
        ->and($page)->toContain('href="'.e(route('citizen.sign-in')).'" data-account="to-sign-in"')
        ->and($page)->not->toContain('data-proof-of-work');
});

it('sets a new password with the code from the email, and ends every sign-in', function (string $login) {
    prpConfirmedAndSignedOut();
    $elsewhere = app(PasswordSignIn::class)->signIn(PRP_PHONE, PRP_WORDS);

    $this->post('/en/forgot-password', ['phone' => $login])->assertRedirect(route('citizen.password.code'));
    $held = session(CitizenPasswordReset::RESET);
    expect(array_keys($held))->toBe(['id', 'until'])
        ->and(prpMail($held['id'])->purpose)->toBe('reset')
        ->and(json_encode(session()->all()))->not->toContain('911000821')->not->toContain('911 000 821')->not->toContain(PRP_EMAIL);

    $response = $this->get('/en/forgot-password/code')->assertOk();
    $page = (string) $response->getContent();
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($page)->toContain('action="'.e(route('citizen.password.finish')).'" data-account="reset-form"')
        ->and($page)->toMatch('#<input class="code-input" id="code" name="code" type="text" required maxlength="16" inputmode="numeric" autocomplete="one-time-code"\s*>#')
        ->and($page)->toMatch('#<input id="password" name="password" type="password" required minlength="8" maxlength="128" autocomplete="new-password"#')
        ->and($page)->toContain('<button class="password-show" type="button" hidden aria-pressed="false" aria-controls="password" data-show-password')
        ->and($page)->toContain('href="'.e(route('citizen.password.forgot')).'" data-account="new-code"')
        ->and($page)->not->toContain('911000821')->not->toContain('911 000 821')->not->toContain(PRP_EMAIL);

    $this->post('/en/forgot-password/code', ['code' => prpCode($held['id']), 'password' => PRP_NEW_WORDS])->assertRedirect(route('citizen.sign-in'));
    expect((string) $this->get('/en/sign-in')->assertOk()->getContent())->toContain(e(__('account.reset.done', [], 'en')))
        ->and(session()->has(CitizenPasswordReset::RESET))->toBeFalse()
        ->and(session()->has(SignedInAccount::SESSION))->toBeFalse()
        ->and(app(AccountSessions::class)->check($elsewhere->token))->toBeNull();

    $this->get('/en/forgot-password/code')->assertRedirect(route('citizen.password.forgot'));
    $this->post('/en/sign-in/password', ['phone' => PRP_PHONE, 'password' => PRP_WORDS])->assertRedirect(route('citizen.sign-in'));
    $this->post('/en/sign-in/password', ['phone' => PRP_PHONE, 'password' => PRP_NEW_WORDS])->assertRedirect(route('citizen.account'));
})->with([
    'by the number' => '0911 000 821',
    'by the number after +251' => '911 000 821',
    'by the number in full' => '+251 911 000 821',
]);

it('answers the same when no code was sent', function (string $login) {
    // One account, whose address is not confirmed.
    prpSignUp()->assertRedirect(route('citizen.account.email'));
    $this->post('/en/sign-out');

    $this->post('/en/forgot-password', ['phone' => $login])->assertRedirect(route('citizen.password.code'));
    expect(prpResetMails())->toBe(0)
        ->and((string) $this->get('/en/forgot-password/code')->assertOk()->getContent())->toContain('data-account="reset-form"');

    $this->post('/en/forgot-password/code', ['code' => '123456', 'password' => PRP_NEW_WORDS])->assertRedirect(route('citizen.password.code'));
    expect((string) $this->get('/en/forgot-password/code')->assertOk()->getContent())->toContain(e(__('account.reset.wrong', [], 'en')));

    $this->post('/en/sign-in/password', ['phone' => PRP_PHONE, 'password' => PRP_WORDS])->assertRedirect(route('citizen.account'));
})->with([
    'a number whose address is not confirmed' => PRP_PHONE,
    'a number with no account' => '+251911000899',
]);

it('asks for the mobile number, not an email address, before anything is looked up (ADR-0050; issue #1254)', function (string $typed) {
    prpConfirmedAndSignedOut();

    $this->post('/en/forgot-password', ['phone' => $typed])->assertRedirect(route('citizen.password.forgot'));
    $page = (string) $this->get('/en/forgot-password')->assertOk()->getContent();
    expect($page)->toContain(e(__('account.phone.invalid', [], 'en')))
        ->and($page)->not->toContain(e($typed))
        ->and(prpResetMails())->toBe(0)
        ->and(session()->has(CitizenPasswordReset::RESET))->toBeFalse();

    // The old field starts nothing either.
    $this->post('/en/forgot-password', ['login' => PRP_EMAIL])->assertRedirect(route('citizen.password.forgot'));
    expect(prpResetMails())->toBe(0);
})->with([
    'the confirmed address' => PRP_EMAIL,
    'an address with no account' => 'nobody@example.invalid',
    'a foreign number' => '+12025550123',
    'a number one digit short' => '091100082',
    'neither' => 'not a number',
]);

it('asks again for a wrong code, a code that is not six digits or a password that cannot be used, and puts nothing back', function () {
    prpConfirmedAndSignedOut();
    $this->post('/en/forgot-password', ['phone' => PRP_PHONE])->assertRedirect(route('citizen.password.code'));
    $mail = prpHeld();
    $code = prpCode($mail);
    $wrong = $code === '000000' ? '000001' : '000000';

    foreach ([
        [['code' => $wrong, 'password' => PRP_NEW_WORDS], 'account.reset.wrong'],
        [['code' => '12345', 'password' => PRP_NEW_WORDS], 'api.sign_in.code'],
        [['code' => $code, 'password' => 'seven77'], 'account.create.password_length'],
        [['code' => $code, 'password' => 'password123'], 'account.create.password_breached'],
    ] as [$typed, $error]) {
        $this->post('/en/forgot-password/code', $typed)->assertRedirect(route('citizen.password.code'));
        $page = (string) $this->get('/en/forgot-password/code')->assertOk()->getContent();

        expect($page)->toContain(e(__($error, [], 'en')))
            ->and($page)->toContain('aria-invalid="true"')
            ->and($page)->not->toContain('value="'.$typed['code'].'"')
            ->and($page)->not->toContain($typed['password']);
    }
    expect(prpMail($mail)->wrong_tries)->toBe(1);

    // The right code still works after them.
    $this->post('/en/forgot-password/code', ['code' => $code, 'password' => PRP_NEW_WORDS])->assertRedirect(route('citizen.sign-in'));
    $this->post('/en/sign-in/password', ['phone' => PRP_PHONE, 'password' => PRP_NEW_WORDS])->assertRedirect(route('citizen.account'));
});

it('asks for the number when none is written', function (string $login) {
    $this->post('/en/forgot-password', ['phone' => $login])->assertRedirect(route('citizen.password.forgot'));

    expect((string) $this->get('/en/forgot-password')->assertOk()->getContent())->toContain(e(__('account.forgot.login_needed', [], 'en')))
        ->and(session()->has(CitizenPasswordReset::RESET))->toBeFalse();
})->with([
    'nothing' => '',
    'spaces' => '   ',
    'more than a number can hold' => str_repeat('9', 33),
]);

it('offers no form while email is paused, and promises no code', function () {
    prpConfirmedAndSignedOut();
    prpAsOwner(fn () => DB::update("UPDATE config.channel_settings SET paused = true WHERE channel = 'email'"));

    $page = (string) $this->get('/en/forgot-password')->assertOk()->getContent();
    expect($page)->toContain('data-account="email-off">'.e(__('account.forgot.email_off', [], 'en')))
        ->and($page)->not->toContain('data-account="forgot-form"');

    $this->post('/en/forgot-password', ['phone' => PRP_PHONE])->assertRedirect(route('citizen.password.forgot'));
    expect(session()->has(CitizenPasswordReset::RESET))->toBeFalse()
        ->and(prpResetMails())->toBe(0);
});

it('ends the code form with the code\'s 15 minutes', function () {
    $this->get('/en/forgot-password/code')->assertRedirect(route('citizen.password.forgot'));
    $this->post('/en/forgot-password/code', ['code' => '123456', 'password' => PRP_NEW_WORDS])->assertRedirect(route('citizen.password.forgot'));
    expect((string) $this->get('/en/forgot-password')->getContent())->toContain(e(__('account.reset.ended', [], 'en')));

    prpConfirmedAndSignedOut();
    $this->post('/en/forgot-password', ['phone' => PRP_PHONE])->assertRedirect(route('citizen.password.code'));
    $code = prpCode(prpHeld());

    $this->travel(16)->minutes();

    $this->get('/en/forgot-password/code')->assertRedirect(route('citizen.password.forgot'));
    $this->post('/en/forgot-password/code', ['code' => $code, 'password' => PRP_NEW_WORDS])->assertRedirect(route('citizen.password.forgot'));
    $this->post('/en/sign-in/password', ['phone' => PRP_PHONE, 'password' => PRP_WORDS])->assertRedirect(route('citizen.account'));
});

it('asks for the proof-of-work check when it is on, and starts nothing without it', function () {
    config(['gms.proof_of_work.mode' => 'always']);

    $this->post('/en/forgot-password', ['phone' => PRP_PHONE])->assertRedirect(route('citizen.password.forgot'));
    $page = (string) $this->get('/en/forgot-password')->assertOk()->getContent();

    expect($page)->toContain(e(__('account.sign_in.check_needed', [], 'en')))
        ->and($page)->toMatch('#data-account="forgot-form"\s+data-proof-of-work="[^"]+"#')
        ->and($page)->toContain('<input type="hidden" name="altcha" value="">')
        ->and($page)->not->toContain('911000821')
        ->and(session()->has(CitizenPasswordReset::RESET))->toBeFalse();
});

it('takes a signed-in citizen to My grievances instead', function () {
    prpSignUp(['email' => ''])->assertRedirect(route('citizen.account'));

    $this->get('/en/forgot-password')->assertRedirect(route('citizen.account'));
});
