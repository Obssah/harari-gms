<?php

use App\Actions\Citizen\AccountKeys;
use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\PasswordSignIn;
use App\Http\Controllers\Citizen\SignedInAccount;
use Illuminate\Support\Facades\DB;

/*
| Create an account and sign in with a password on the citizen site (issue
| #1118; ADR-0046; Q302), as the citizen database role. The rules are the
| actions' (AccountPasswordsTest); here, the pages. Synthetic people only.
*/

const WAP_PHONE = '+251911000801';
const WAP_EMAIL = 'filer.two@example.invalid';
const WAP_NAME = 'Synthetic Filer';
const WAP_WORDS = 'four synthetic web words';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** What a visitor types into the create-account form. */
function wapTyped(array $changed = []): array
{
    return $changed + ['name' => WAP_NAME, 'phone' => '0911 000 801', 'email' => '', 'password' => WAP_WORDS];
}

/** How many accounts there are, read as the owner. */
function wapAccounts(): int
{
    DB::statement('RESET ROLE');
    $count = DB::scalar('SELECT count(*) FROM identity.citizen_accounts');
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $count;
}

/** Makes the account on the web, then signs out. With an address, sign-up leads on to the code that confirms it (issue #1135). */
function wapMadeAndSignedOut(array $changed = []): void
{
    test()->post('/en/account/create', wapTyped($changed))->assertRedirect(route(($changed['email'] ?? '') === '' ? 'citizen.account' : 'citizen.account.email'));
    test()->post('/en/sign-out')->assertRedirect(route('citizen.sign-in'));
}

it('shows the create-account form, empty, with the warning about no email address', function () {
    $response = $this->get('/en/account/create')->assertOk();
    $page = (string) $response->getContent();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($page)->toContain('data-account="create-form"')
        ->and($page)->toContain('action="'.e(route('citizen.account.create.send')).'"')
        ->and($page)->toMatch('#<input id="name" name="name" type="text" required maxlength="100" autocomplete="name" value=""#')
        ->and($page)->toMatch('#<span class="phone-prefix" id="phone-prefix">\+251</span>\s*<input class="phone-input" id="phone" name="phone" type="tel" required maxlength="20" inputmode="tel" autocomplete="off"#')
        ->and($page)->toMatch('#<input id="email" name="email" type="email" maxlength="254"#')
        ->and($page)->not->toMatch('#<input id="email"[^>]*required#')
        ->and($page)->toMatch('#<input id="password" name="password" type="password" required minlength="8" maxlength="128" autocomplete="new-password"#')
        ->and($page)->toContain('<button class="password-show" type="button" hidden aria-pressed="false" aria-controls="password" data-show-password')
        ->and($page)->toContain('data-account="no-email">'.e(__('account.create.no_email', [], 'en')))
        ->and($page)->toContain('href="'.e(route('citizen.sign-in')).'" data-account="to-sign-in"')
        ->and($page)->not->toContain('data-proof-of-work');
});

it('makes the account, signs in at once, and says so once', function () {
    $this->post('/en/account/create', wapTyped(['email' => WAP_EMAIL]))->assertRedirect(route('citizen.account.email'));

    $held = session(SignedInAccount::SESSION);
    expect(array_keys($held))->toBe(['token', 'expires_at'])
        ->and(app(AccountSessions::class)->check($held['token']))->not->toBeNull()
        ->and(wapAccounts())->toBe(1)
        ->and(json_encode(session()->all()))->not->toContain(WAP_WORDS)->not->toContain('911000801')->not->toContain(WAP_EMAIL);

    expect((string) $this->get('/en/account')->assertOk()->getContent())->toContain('data-account="made"')
        ->and((string) $this->get('/en/account')->assertOk()->getContent())->not->toContain('data-account="made"');

    // Signed in, the two forms lead on to My grievances.
    $this->get('/en/account/create')->assertRedirect(route('citizen.account'));
    $this->get('/en/sign-in')->assertRedirect(route('citizen.account'));
});

it('asks again without putting the number, the address or the password back', function (array $changed, string $error) {
    $this->post('/en/account/create', wapTyped($changed))->assertRedirect(route('citizen.account.create'));

    $page = (string) $this->get('/en/account/create')->assertOk()->getContent();
    $typed = wapTyped($changed);
    expect($page)->toContain(e(__($error, [], 'en')))
        ->and($page)->toContain('data-account="error"')
        ->and(session()->has(SignedInAccount::SESSION))->toBeFalse()
        ->and(wapAccounts())->toBe(0);
    foreach (['phone', 'email', 'password'] as $field) {
        if (trim($typed[$field]) !== '') {
            expect($page)->not->toContain(e($typed[$field]));
        }
    }
    if ($error !== 'account.details.name_invalid') {
        expect($page)->toContain('value="'.e(WAP_NAME).'"');
    }
})->with([
    'no number' => [['phone' => ''], 'account.phone.invalid'],
    'a foreign number' => [['phone' => '+12025550123'], 'account.phone.invalid'],
    'no name' => [['name' => '  '], 'account.details.name_invalid'],
    'not an address' => [['email' => 'filer.two.example.invalid'], 'account.create.email_invalid'],
    'a short password' => [['password' => 'seven77'], 'account.create.password_length'],
    'a breached password' => [['password' => 'password123'], 'account.create.password_breached'],
]);

it('says when the number already has an account, and makes no second one', function () {
    wapMadeAndSignedOut();

    $this->post('/en/account/create', wapTyped(['password' => 'other synthetic web words']))->assertRedirect(route('citizen.account.create'));

    expect((string) $this->get('/en/account/create')->getContent())->toContain(e(__('account.create.taken', [], 'en')))
        ->and(wapAccounts())->toBe(1)
        ->and(session()->has(SignedInAccount::SESSION))->toBeFalse();
});

it('shows the password form first, and the phone code as a second way while SMS is open', function () {
    $page = (string) $this->get('/en/sign-in')->assertOk()->getContent();

    expect($page)->toContain('<h1>'.e(__('account.sign_in.title', [], 'en')).'</h1>')
        ->and($page)->toContain('action="'.e(route('citizen.sign-in.password')).'" data-account="password-form"')
        ->and($page)->toMatch('#<span class="phone-prefix" id="sign-in-phone-prefix">\+251</span>\s*<input class="phone-input" id="sign-in-phone" name="phone" type="tel" required maxlength="20" inputmode="tel" autocomplete="username"#')
        ->and($page)->not->toContain('name="login"')
        ->and($page)->toMatch('#<input id="password" name="password" type="password" required maxlength="128" autocomplete="current-password"#')
        ->and($page)->toContain('href="'.e(route('citizen.account.create')).'" data-account="to-create"')
        ->and($page)->toMatch('#<details class="auth-other" data-account="sms-way"\s*>#')
        ->and(strpos($page, 'data-account="password-form"'))->toBeLessThan((int) strpos($page, 'data-account="phone-form"'));
});

it('signs in with the number and the password, and out, and in again', function () {
    wapMadeAndSignedOut();

    $this->post('/en/sign-in/password', ['phone' => '0911000801', 'password' => WAP_WORDS])->assertRedirect(route('citizen.account'));
    $token = session(SignedInAccount::SESSION)['token'];
    expect(app(AccountSessions::class)->check($token))->not->toBeNull()
        ->and((string) $this->get('/en/account')->assertOk()->getContent())->not->toContain('data-account="failed-tries"');

    $this->post('/en/sign-out')->assertRedirect(route('citizen.sign-in'));
    expect(app(AccountSessions::class)->check($token))->toBeNull();
    $this->get('/en/account')->assertRedirect(route('citizen.sign-in'));

    $this->post('/am/sign-in/password', ['phone' => WAP_PHONE, 'password' => WAP_WORDS])->assertRedirect(route('citizen.account'));
});

it('answers a wrong password and an unknown number alike, puts nothing back, then warns once signed in', function () {
    wapMadeAndSignedOut();

    $this->post('/en/sign-in/password', ['phone' => WAP_PHONE, 'password' => 'a wrong synthetic guess'])->assertRedirect(route('citizen.sign-in'));
    $wrong = (string) $this->get('/en/sign-in')->assertOk()->getContent();
    $this->post('/en/sign-in/password', ['phone' => '+251911000899', 'password' => WAP_WORDS])->assertRedirect(route('citizen.sign-in'));
    $unknown = (string) $this->get('/en/sign-in')->assertOk()->getContent();

    expect($wrong)->toContain(e(__('account.sign_in.wrong_password', [], 'en')))
        ->and($unknown)->toContain(e(__('account.sign_in.wrong_password', [], 'en')))
        ->and($wrong)->not->toContain('911000801')
        ->and($wrong)->not->toContain('a wrong synthetic guess')
        ->and($unknown)->not->toContain('911000899')
        ->and(session()->has(SignedInAccount::SESSION))->toBeFalse();

    $this->post('/en/sign-in/password', ['phone' => WAP_PHONE, 'password' => WAP_WORDS])->assertRedirect(route('citizen.account'));
    expect((string) $this->get('/en/account')->assertOk()->getContent())->toContain('data-account="failed-tries"');
});

it('asks for the number and a password when one is missing', function (array $typed) {
    $this->post('/en/sign-in/password', $typed)->assertRedirect(route('citizen.sign-in'));

    expect((string) $this->get('/en/sign-in')->getContent())->toContain(e(__('account.sign_in.login_needed', [], 'en')));
})->with([
    'no number' => [['phone' => '  ', 'password' => WAP_WORDS]],
    'no password' => [['phone' => WAP_PHONE, 'password' => '']],
    'nothing' => [[]],
]);

it('signs in by the mobile number only: an email address, even a confirmed one, is refused as not a number (ADR-0050; issue #1254)', function () {
    wapMadeAndSignedOut(['email' => WAP_EMAIL]);
    DB::statement('RESET ROLE');
    DB::update('UPDATE identity.citizen_accounts SET email_verified_at = clock_timestamp() WHERE email_lookup = ?', [app(AccountKeys::class)->email(WAP_EMAIL)]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    $this->post('/en/sign-in/password', ['phone' => 'Filer.Two@example.invalid', 'password' => WAP_WORDS])->assertRedirect(route('citizen.sign-in'));
    $page = (string) $this->get('/en/sign-in')->getContent();
    expect($page)->toContain(e(__('account.phone.invalid', [], 'en')))
        ->and($page)->not->toContain('example.invalid')
        ->and(session()->has(SignedInAccount::SESSION))->toBeFalse();

    // The old field signs in nobody, and the sign-in itself never looks an address up.
    $this->post('/en/sign-in/password', ['login' => WAP_EMAIL, 'password' => WAP_WORDS])->assertRedirect(route('citizen.sign-in'));
    expect(session()->has(SignedInAccount::SESSION))->toBeFalse()
        ->and(app(PasswordSignIn::class)->signIn(WAP_EMAIL, WAP_WORDS))->toBeNull();

    foreach (['0911000801', '911 000 801', '+251 911 000 801', '(+251) 911-000-801'] as $typed) {
        $this->post('/en/sign-in/password', ['phone' => $typed, 'password' => WAP_WORDS])->assertRedirect(route('citizen.account'));
        $this->post('/en/sign-out');
    }
});

it('asks for the proof-of-work check on both forms when it is on, and does nothing without it', function () {
    wapMadeAndSignedOut();
    config(['gms.proof_of_work.mode' => 'always']);

    $this->post('/en/sign-in/password', ['phone' => WAP_PHONE, 'password' => WAP_WORDS])->assertRedirect(route('citizen.sign-in'));
    $signIn = (string) $this->get('/en/sign-in')->getContent();

    $this->post('/en/account/create', wapTyped(['phone' => '0911 000 802']))->assertRedirect(route('citizen.account.create'));
    $create = (string) $this->get('/en/account/create')->getContent();

    expect(session()->has(SignedInAccount::SESSION))->toBeFalse()
        ->and(wapAccounts())->toBe(1)
        ->and($signIn)->toMatch('#data-account="password-form"\s+data-proof-of-work="[^"]+"#')
        ->and($signIn)->not->toMatch('#data-account="phone-form"\s+data-proof-of-work#')
        ->and($signIn)->toContain('<input type="hidden" name="altcha" value="">')
        ->and($create)->toMatch('#data-account="create-form"\s+data-proof-of-work="[^"]+"#')
        ->and($create)->toContain('<input type="hidden" name="altcha" value="">');
});
