<?php

use App\Actions\Citizen\AccountKeys;
use App\Http\Controllers\Citizen\AccountEmailPage;
use App\Http\Controllers\Citizen\SignedInAccount;
use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Changing the password and the email address of a citizen account on the
| web (issue #1139; ADR-0046; threat model §20), as the citizen database
| role. The rules are the actions' (AccountChangesTest); here, the pages.
| Synthetic people only; every test is rolled back.
*/

const ACP_PHONE = '+251911000841';
const ACP_LOGIN = '0911 000 841';
const ACP_EMAIL = 'filer.four@example.invalid';
const ACP_NEW_EMAIL = 'moved.filer@example.invalid';
const ACP_NEW_MASKED = 'm•••@example.invalid';
const ACP_WORDS = 'four synthetic page words';
const ACP_NEW_WORDS = 'another set of page words';
const ACP_NOT_WORDS = 'not the right words';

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
function acpAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** A visitor creates an account on the web, with an address unless $changed says otherwise. */
function acpSignUp(array $changed = []): TestResponse
{
    return test()->post('/en/account/create', $changed + ['name' => 'Synthetic Filer', 'phone' => ACP_LOGIN, 'email' => ACP_EMAIL, 'password' => ACP_WORDS]);
}

/** @return list<object> every mail, oldest first */
function acpMails(): array
{
    return acpAsOwner(fn (): array => DB::select('SELECT * FROM identity.account_mails ORDER BY requested_at, id'));
}

/** The code, opened before it is sent, as the sender would. */
function acpCode(string $mail): string
{
    $row = acpAsOwner(fn (): object => DB::selectOne('SELECT * FROM identity.account_mails WHERE id = ?', [$mail]));

    return app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.account_mails')['code_enc'];
}

/** The mail the session holds for the open confirmation. */
function acpHeld(): string
{
    return session(AccountEmailPage::CONFIRM)['id'];
}

/** A new account whose address is confirmed, signed in. */
function acpConfirmed(): void
{
    acpSignUp();
    test()->post('/en/account/email', ['code' => acpCode(acpHeld())]);
}

function acpAccount(): object
{
    $lookup = app(AccountKeys::class)->phone(ACP_PHONE);

    return acpAsOwner(fn (): object => DB::selectOne('SELECT * FROM identity.citizen_accounts WHERE phone_lookup = ?', [$lookup]));
}

function acpDetails(string $locale = 'en'): string
{
    return (string) test()->get("/{$locale}/account/details")->assertOk()->getContent();
}

function acpPauseEmail(bool $paused): void
{
    acpAsOwner(fn () => DB::update("UPDATE config.channel_settings SET paused = ? WHERE channel = 'email'", [$paused]));
}

it('shows the password card and the form for another address on the account page', function () {
    acpSignUp();

    $response = $this->get('/en/account/details')->assertOk();
    $page = (string) $response->getContent();
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($page)->toContain('id="password" data-account="password"')
        ->and($page)->toContain('data-account="has-password">'.e(__('account.password.hint', [], 'en')))
        ->and($page)->toContain('action="'.e(route('citizen.account.password')).'" data-account="password-form"')
        ->and($page)->toContain('<input id="current-password" name="current_password" type="password" required maxlength="128" autocomplete="current-password"')
        ->and($page)->toContain('<input id="new-password" name="password" type="password" required minlength="8" maxlength="128" autocomplete="new-password" aria-describedby="new-password-hint"')
        ->and($page)->toMatch('#<details class="auth-other account-change" data-account="email-change"\s*>#')
        ->and($page)->toContain('<summary>'.e(__('account.email.change', [], 'en')).'</summary>')
        ->and($page)->toContain('action="'.e(route('citizen.account.email.change')).'" data-account="email-change-form"')
        ->and($page)->toContain('<input id="new-email" name="new_email" type="email" required maxlength="254" autocomplete="email" aria-describedby="new-email-hint"')
        ->and($page)->toContain('<input id="email-password" name="email_password" type="password" required maxlength="128" autocomplete="current-password"')
        ->and($page)->toContain('name="remove" value="1" formnovalidate data-account="email-remove"')
        // Each "Show" button has its own field.
        ->and(substr_count($page, 'data-show-password'))->toBe(3)
        ->and($page)->toContain('aria-controls="current-password"')
        ->and($page)->toContain('aria-controls="new-password"')
        ->and($page)->toContain('aria-controls="email-password"')
        // Nothing typed at sign-up is on the page.
        ->and($page)->not->toContain(ACP_EMAIL)
        ->and($page)->not->toContain(ACP_WORDS)
        ->and(acpDetails('am'))->toContain(e(__('account.password.title', [], 'am')))
        ->toContain(e(__('account.password.submit', [], 'am')))
        ->toContain(e(__('account.email.save', [], 'am')));
});

it('offers an account without an address to add one, and nothing to remove', function () {
    acpSignUp(['email' => '']);

    expect(acpDetails())->toContain('<summary>'.e(__('account.email.add', [], 'en')).'</summary>')
        ->not->toContain('data-account="email-remove"')
        ->not->toContain(e(__('account.email.remove_hint', [], 'en')));
});

it('changes the password, signs this browser out, and signs in with the new one only', function () {
    acpSignUp();

    $this->post('/en/account/password', ['current_password' => ACP_WORDS, 'password' => ACP_NEW_WORDS])
        ->assertRedirect(route('citizen.sign-in'))
        ->assertSessionHas('status', __('account.password.changed', [], 'en'))
        ->assertHeader('Clear-Site-Data', '"cache"');

    expect(session()->has(SignedInAccount::SESSION))->toBeFalse()
        ->and(session()->has(AccountEmailPage::CONFIRM))->toBeFalse()
        ->and(json_encode(session()->all()))->not->toContain(ACP_WORDS)->not->toContain(ACP_NEW_WORDS)
        ->and((string) $this->get('/en/sign-in')->assertOk()->getContent())->toContain(e(__('account.password.changed', [], 'en')));

    $this->get('/en/account/details')->assertRedirect(route('citizen.sign-in'));
    $this->post('/en/sign-in/password', ['phone' => ACP_LOGIN, 'password' => ACP_WORDS])->assertRedirect(route('citizen.sign-in'));
    $this->post('/en/sign-in/password', ['phone' => ACP_LOGIN, 'password' => ACP_NEW_WORDS])->assertRedirect(route('citizen.account'));
});

it('refuses a wrong current password, counts it, and puts neither password back', function () {
    acpSignUp();

    $this->post('/en/account/password', ['current_password' => ACP_NOT_WORDS, 'password' => ACP_NEW_WORDS])
        ->assertRedirect(route('citizen.account.details').'#password');

    $page = acpDetails();
    expect($page)->toContain('<p class="error" id="current-password-error" role="alert">'.e(__('account.password.wrong', [], 'en')).'</p>')
        ->and($page)->toContain('aria-invalid="true" aria-describedby="current-password-error"')
        ->and($page)->not->toContain(ACP_NOT_WORDS)
        ->and($page)->not->toContain(ACP_NEW_WORDS)
        ->and(json_encode(session()->all()))->not->toContain(ACP_NOT_WORDS)->not->toContain(ACP_NEW_WORDS)
        ->and(acpAccount()->wrong_tries)->toBe(1)
        ->and(session()->has(SignedInAccount::SESSION))->toBeTrue();

    // No current password at all is not a try.
    $this->post('/en/account/password', ['password' => ACP_NEW_WORDS])->assertRedirect(route('citizen.account.details').'#password');
    expect(acpDetails())->toContain(e(__('account.password.wrong', [], 'en')))
        ->and(acpAccount()->wrong_tries)->toBe(1);
});

it('tries nothing for a new password that cannot be used', function (string $new, string $key) {
    acpSignUp();

    $this->post('/en/account/password', ['current_password' => ACP_WORDS, 'password' => $new])
        ->assertRedirect(route('citizen.account.details').'#password');

    $page = acpDetails();
    expect($page)->toContain('<p class="error" id="new-password-error" role="alert">'.e(__($key, [], 'en')).'</p>')
        ->and($page)->toContain('aria-describedby="new-password-hint new-password-error"')
        ->and(acpAccount()->wrong_tries)->toBe(0)
        ->and(session()->has(SignedInAccount::SESSION))->toBeTrue();

    $this->post('/en/sign-out');
    $this->post('/en/sign-in/password', ['phone' => ACP_LOGIN, 'password' => ACP_WORDS])->assertRedirect(route('citizen.account'));
})->with([
    'too short' => ['short', 'account.create.password_length'],
    'in the lists of leaked passwords' => ['password123', 'account.create.password_breached'],
    'the same as the current one' => [ACP_WORDS, 'account.password.same'],
]);

it('pauses after five wrong current passwords, and says so', function () {
    acpSignUp();

    foreach (range(1, 5) as $try) {
        $this->post('/en/account/password', ['current_password' => ACP_NOT_WORDS, 'password' => ACP_NEW_WORDS]);
    }
    $this->post('/en/account/password', ['current_password' => ACP_WORDS, 'password' => ACP_NEW_WORDS])
        ->assertRedirect(route('citizen.account.details').'#password');

    expect(acpDetails())->toContain(e(__('account.password.paused', [], 'en')))
        ->and(acpAccount()->wrong_tries)->toBe(5)
        ->and(session()->has(SignedInAccount::SESSION))->toBeTrue();

    // The form for another address asks the same password, and waits with it.
    $this->post('/en/account/email/change', ['new_email' => ACP_NEW_EMAIL, 'email_password' => ACP_WORDS])
        ->assertRedirect(route('citizen.account.details').'#email');
    expect(acpDetails())->toContain('<p class="error" id="email-password-error" role="alert">'.e(__('account.password.paused', [], 'en')).'</p>');
});

it('gives the account another address and goes on to its code', function () {
    acpConfirmed();
    $before = count(acpMails());

    $this->post('/en/account/email/change', ['new_email' => ' '.ACP_NEW_EMAIL.' ', 'email_password' => ACP_WORDS])
        ->assertRedirect(route('citizen.account.email'));

    $mails = acpMails();
    expect($mails)->toHaveCount($before + 1)
        ->and($mails[$before]->purpose)->toBe('confirm')
        ->and(acpHeld())->toBe($mails[$before]->id)
        ->and(json_encode(session()->all()))->not->toContain(ACP_NEW_EMAIL)->not->toContain(ACP_WORDS)
        ->and((string) $this->get('/en/account/email')->assertOk()->getContent())
        ->toContain('data-account="sent-to">'.e(__('account.email.confirm_lead', ['address' => ACP_NEW_MASKED], 'en')))
        ->not->toContain(ACP_NEW_EMAIL);

    // Until its code is typed, the new address is not confirmed.
    expect(acpDetails())->toContain('<b data-account="address">'.ACP_NEW_MASKED.'</b> <span class="chip chip-wait" data-account="email-state">');

    $this->post('/en/account/email', ['code' => acpCode(acpHeld())])->assertRedirect(route('citizen.account.details').'#email');
    expect(acpDetails())->toContain('<b data-account="address">'.ACP_NEW_MASKED.'</b> <span class="chip chip-ok" data-account="email-state">');

    // The new address is the confirmed one now; the old one is gone.
    $confirmed = fn (string $address): int => (int) acpAsOwner(fn (): mixed => DB::scalar(
        'SELECT count(*) FROM identity.citizen_accounts WHERE email_lookup = ? AND email_verified_at IS NOT NULL',
        [app(AccountKeys::class)->email($address)],
    ));
    expect($confirmed(ACP_NEW_EMAIL))->toBe(1)
        ->and($confirmed(ACP_EMAIL))->toBe(0);

    // An address is for a forgotten password only: it signs in nobody; the number does (ADR-0050; issue #1254).
    $this->post('/en/sign-out');
    $this->post('/en/sign-in/password', ['phone' => ACP_NEW_EMAIL, 'password' => ACP_WORDS])->assertRedirect(route('citizen.sign-in'));
    $this->post('/en/sign-in/password', ['phone' => ACP_LOGIN, 'password' => ACP_WORDS])->assertRedirect(route('citizen.account'));
});

it('removes the address after the current password', function () {
    acpConfirmed();

    $this->post('/en/account/email/change', ['remove' => '1', 'new_email' => '', 'email_password' => ACP_WORDS])
        ->assertRedirect(route('citizen.account.details').'#email')
        ->assertSessionHas('status', __('account.email.removed', [], 'en'));

    $page = acpDetails();
    $row = acpAccount();
    expect($page)->toContain('data-account="status">'.e(__('account.email.removed', [], 'en')))
        ->and($page)->toContain('data-account="no-email"')
        ->and($page)->toContain('<summary>'.e(__('account.email.add', [], 'en')).'</summary>')
        ->and($page)->not->toContain('data-account="email-remove"')
        ->and([$row->email_lookup, $row->email_verified_at])->toBe([null, null]);

    // Nothing is left to remove.
    $this->post('/en/account/email/change', ['remove' => '1', 'email_password' => ACP_WORDS])
        ->assertRedirect(route('citizen.account.details').'#email')
        ->assertSessionMissing('status');
});

it('asks the current password before the address changes, and puts nothing back', function () {
    acpConfirmed();
    $mails = count(acpMails());

    $this->post('/en/account/email/change', ['new_email' => ACP_NEW_EMAIL, 'email_password' => ACP_NOT_WORDS])
        ->assertRedirect(route('citizen.account.details').'#email');

    $page = acpDetails();
    expect($page)->toMatch('#<details class="auth-other account-change" data-account="email-change"\s+open\s*>#')
        ->and($page)->toContain('<p class="error" id="email-password-error" role="alert">'.e(__('account.password.wrong', [], 'en')).'</p>')
        ->and($page)->toContain('aria-invalid="true" aria-describedby="email-password-error"')
        ->and($page)->not->toContain(ACP_NEW_EMAIL)
        ->and($page)->not->toContain(ACP_NOT_WORDS)
        ->and($page)->toContain('class="chip chip-ok"')
        ->and(acpAccount()->wrong_tries)->toBe(1)
        ->and(acpMails())->toHaveCount($mails);

    // The same for taking the address away.
    $this->post('/en/account/email/change', ['remove' => '1', 'email_password' => ACP_NOT_WORDS])
        ->assertRedirect(route('citizen.account.details').'#email');
    expect(acpDetails())->toContain('class="chip chip-ok"')
        ->and(acpAccount()->wrong_tries)->toBe(2);
});

it('tries nothing for an address that cannot be used, or the one the account has', function (string $address, string $key) {
    acpConfirmed();
    $mails = count(acpMails());

    $this->post('/en/account/email/change', ['new_email' => $address, 'email_password' => ACP_WORDS])
        ->assertRedirect(route('citizen.account.details').'#email');

    $page = acpDetails();
    expect($page)->toContain('<p class="error" id="new-email-error" role="alert">'.e(__($key, [], 'en')).'</p>')
        ->and($page)->toContain('aria-describedby="new-email-hint new-email-error"')
        ->and($page)->toContain('class="chip chip-ok"')
        ->and(acpMails())->toHaveCount($mails);
})->with([
    'nothing' => ['', 'account.email.invalid'],
    'no address' => ['not an address', 'account.email.invalid'],
    'too long' => [str_repeat('a', 250).'@example.invalid', 'account.email.invalid'],
    'the same address, in capitals' => [strtoupper(ACP_EMAIL), 'account.email.same'],
]);

it('saves the address without a code while email is paused, and says so', function () {
    acpSignUp(['email' => '']);
    acpPauseEmail(true);

    $this->post('/en/account/email/change', ['new_email' => ACP_NEW_EMAIL, 'email_password' => ACP_WORDS])
        ->assertRedirect(route('citizen.account.details').'#email')
        ->assertSessionHas('status', __('account.email.saved', [], 'en'));

    $page = acpDetails();
    expect($page)->toContain('<b data-account="address">'.ACP_NEW_MASKED.'</b> <span class="chip chip-wait" data-account="email-state">')
        ->and($page)->toContain('data-account="email-off"')
        ->and(session()->has(AccountEmailPage::CONFIRM))->toBeFalse()
        ->and(acpMails())->toBe([]);
});

it('asks for a sign-in on both forms', function () {
    $this->post('/en/account/password', ['current_password' => ACP_WORDS, 'password' => ACP_NEW_WORDS])->assertRedirect(route('citizen.sign-in'));
    $this->post('/en/account/email/change', ['new_email' => ACP_NEW_EMAIL, 'email_password' => ACP_WORDS])->assertRedirect(route('citizen.sign-in'));
});
