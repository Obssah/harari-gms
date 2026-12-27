<?php

use App\Http\Controllers\Citizen\AccountEmailPage;
use App\Http\Controllers\Citizen\SignedInAccount;
use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Confirming the email address of a citizen account on the web (issue
| #1135; ADR-0046; threat model §18), as the citizen database role. The
| rules are the actions' (AccountMailsTest); here, the pages. Synthetic
| people only; every test is rolled back.
*/

const AEP_PHONE = '+251911000811';
const AEP_EMAIL = 'filer.three@example.invalid';
const AEP_MASKED = 'f•••@example.invalid';
const AEP_WORDS = 'four synthetic page words';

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
function aepAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** A visitor creates an account on the web, with an address unless $changed says otherwise. */
function aepSignUp(array $changed = []): TestResponse
{
    return test()->post('/en/account/create', $changed + ['name' => 'Synthetic Filer', 'phone' => '0911 000 811', 'email' => AEP_EMAIL, 'password' => AEP_WORDS]);
}

/** @return list<object> every mail, oldest first */
function aepMails(): array
{
    return aepAsOwner(fn (): array => DB::select('SELECT * FROM identity.account_mails ORDER BY requested_at, id'));
}

/** The code, opened before it is sent, as the sender would. */
function aepCode(string $mail): string
{
    $row = aepAsOwner(fn (): object => DB::selectOne('SELECT * FROM identity.account_mails WHERE id = ?', [$mail]));

    return app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.account_mails')['code_enc'];
}

/** The mail the session holds for the open confirmation. */
function aepHeld(): string
{
    return session(AccountEmailPage::CONFIRM)['id'];
}

function aepPauseEmail(bool $paused): void
{
    aepAsOwner(fn () => DB::update("UPDATE config.channel_settings SET paused = ? WHERE channel = 'email'", [$paused]));
}

it('takes a new account with an address on to the code form, the address half hidden', function () {
    aepSignUp()->assertRedirect(route('citizen.account.email'));

    $held = session(AccountEmailPage::CONFIRM);
    $mails = aepMails();
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->purpose)->toBe('confirm')
        ->and(array_keys($held))->toBe(['id', 'until'])
        ->and($held['id'])->toBe($mails[0]->id)
        ->and(session()->has(SignedInAccount::SESSION))->toBeTrue()
        ->and(json_encode(session()->all()))->not->toContain(AEP_EMAIL)->not->toContain(AEP_WORDS)->not->toContain('911000811');

    $response = $this->get('/en/account/email')->assertOk();
    $page = (string) $response->getContent();
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($page)->toContain('data-account="made"')
        ->and($page)->toContain('data-account="sent-to">'.e(__('account.email.confirm_lead', ['address' => AEP_MASKED], 'en')))
        ->and($page)->not->toContain(AEP_EMAIL)
        ->and($page)->toContain('action="'.e(route('citizen.account.email.confirm')).'" data-account="confirm-form"')
        ->and($page)->toMatch('#<input class="code-input" id="code" name="code" type="text" required maxlength="16" inputmode="numeric" autocomplete="one-time-code"\s*>#')
        ->and($page)->toContain('href="'.e(route('citizen.account')).'" data-account="later"')
        ->and((string) $this->get('/en/account/email')->assertOk()->getContent())->not->toContain('data-account="made"');
});

it('confirms the address with the right code, and the address then signs in', function () {
    aepSignUp();

    $this->post('/en/account/email', ['code' => aepCode(aepHeld())])->assertRedirect(route('citizen.account.details').'#email');
    $page = (string) $this->get('/en/account/details')->assertOk()->getContent();
    expect(session()->has(AccountEmailPage::CONFIRM))->toBeFalse()
        ->and($page)->toContain(e(__('account.email.confirmed', [], 'en')))
        ->and($page)->toContain('<b data-account="address">'.AEP_MASKED.'</b> <span class="chip chip-ok" data-account="email-state">'.e(__('account.email.confirmed_chip', [], 'en')).'</span>')
        ->and($page)->not->toContain(AEP_EMAIL)
        ->and($page)->not->toContain('data-account="email-form"');

    // Nothing is left to confirm: no form and no new code.
    $mails = count(aepMails());
    $this->get('/en/account/email')->assertRedirect(route('citizen.account.details').'#email');
    $this->post('/en/account/email/code')->assertRedirect(route('citizen.account.details').'#email');
    expect(aepMails())->toHaveCount($mails);

    // The confirmed address is for a forgotten password only: it signs in nobody; the number does (ADR-0050; issue #1254).
    $this->post('/en/sign-out')->assertRedirect(route('citizen.sign-in'));
    $this->post('/en/sign-in/password', ['phone' => 'Filer.Three@example.invalid', 'password' => AEP_WORDS])->assertRedirect(route('citizen.sign-in'));
    expect(session()->has(SignedInAccount::SESSION))->toBeFalse();
    $this->post('/en/sign-in/password', ['phone' => AEP_PHONE, 'password' => AEP_WORDS])->assertRedirect(route('citizen.account'));
});

it('counts a wrong code, does not count one that is not six digits, and puts neither back', function () {
    aepSignUp();
    $wrong = aepCode(aepHeld()) === '000000' ? '000001' : '000000';

    $this->post('/en/account/email', ['code' => $wrong])->assertRedirect(route('citizen.account.email'));
    $page = (string) $this->get('/en/account/email')->assertOk()->getContent();
    expect($page)->toContain(e(__('account.email.wrong', [], 'en')))
        ->and($page)->toContain('aria-invalid="true"')
        ->and($page)->not->toContain('value="'.$wrong.'"')
        ->and(aepMails()[0]->wrong_tries)->toBe(1);

    $this->post('/en/account/email', ['code' => '12345'])->assertRedirect(route('citizen.account.email'));
    expect((string) $this->get('/en/account/email')->getContent())->toContain(e(__('api.sign_in.code', [], 'en')))
        ->and(aepMails()[0]->wrong_tries)->toBe(1);

    // The address still opens nothing.
    $this->post('/en/sign-out');
    $this->post('/en/sign-in/password', ['phone' => AEP_EMAIL, 'password' => AEP_WORDS])->assertRedirect(route('citizen.sign-in'));
});

it('lets the citizen leave it for later and ask for a new code from the account page', function () {
    aepSignUp();
    $first = aepHeld();

    $page = (string) $this->get('/en/account/details')->assertOk()->getContent();
    expect($page)->toContain('<b data-account="address">'.AEP_MASKED.'</b> <span class="chip chip-wait" data-account="email-state">'.e(__('account.email.unconfirmed_chip', [], 'en')).'</span>')
        ->and($page)->toContain(e(__('account.email.unconfirmed', [], 'en')))
        ->and($page)->toContain('action="'.e(route('citizen.account.email.send')).'" data-account="email-form"')
        ->and($page)->not->toContain(AEP_EMAIL);

    $this->post('/en/account/email/code')->assertRedirect(route('citizen.account.email'));
    $second = aepHeld();
    expect($second)->not->toBe($first)
        ->and(aepMails())->toHaveCount(2)
        ->and((string) $this->get('/en/account/email')->assertOk()->getContent())->not->toContain('data-account="made"');

    $this->post('/en/account/email', ['code' => aepCode($second)])->assertRedirect(route('citizen.account.details').'#email');
    expect((string) $this->get('/en/account/details')->getContent())->toContain('class="chip chip-ok"');
});

it('says when no more codes can go to the address for now', function () {
    aepSignUp();
    $this->post('/en/account/email/code')->assertRedirect(route('citizen.account.email'));
    $this->post('/en/account/email/code')->assertRedirect(route('citizen.account.email'));

    $this->post('/en/account/email/code')->assertRedirect(route('citizen.account.details').'#email');

    expect((string) $this->get('/en/account/details')->getContent())->toContain('data-account="email-error">'.e(__('account.email.limit', [], 'en')))
        ->and(aepMails())->toHaveCount(3);
});

it('makes the account while email is paused, and offers no code until it is back', function () {
    aepPauseEmail(true);

    aepSignUp()->assertRedirect(route('citizen.account'));
    $page = (string) $this->get('/en/account/details')->assertOk()->getContent();
    expect(session()->has(AccountEmailPage::CONFIRM))->toBeFalse()
        ->and(aepMails())->toBe([])
        ->and($page)->toContain('data-account="email-off">'.e(__('account.email.off', [], 'en')))
        ->and($page)->toContain('class="chip chip-wait"')
        ->and($page)->not->toContain('data-account="email-form"');

    $this->post('/en/account/email/code')->assertRedirect(route('citizen.account.details').'#email');
    expect((string) $this->get('/en/account/details')->getContent())->toContain('data-account="email-off"')
        ->and(aepMails())->toBe([]);

    aepPauseEmail(false);
    $this->post('/en/account/email/code')->assertRedirect(route('citizen.account.email'));
});

it('shows an account without an address that it has none, and sends nothing', function () {
    aepSignUp(['email' => ''])->assertRedirect(route('citizen.account'));

    $page = (string) $this->get('/en/account/details')->assertOk()->getContent();
    expect($page)->toContain('id="email" data-account="email"')
        ->and($page)->toContain('data-account="no-email">'.e(__('account.email.none', [], 'en')))
        ->and($page)->not->toContain('data-account="email-state"')
        ->and($page)->not->toContain('data-account="email-form"');

    $this->post('/en/account/email/code')->assertRedirect(route('citizen.account.details').'#email');
    $this->get('/en/account/email')->assertRedirect(route('citizen.account.details').'#email');
    expect(aepMails())->toBe([]);
});

it('ends the form with the code\'s 15 minutes', function () {
    aepSignUp();
    $code = aepCode(aepHeld());

    $this->travel(16)->minutes();

    $this->get('/en/account/email')->assertRedirect(route('citizen.account.details').'#email');
    $this->post('/en/account/email', ['code' => $code])->assertRedirect(route('citizen.account.details').'#email');
    $page = (string) $this->get('/en/account/details')->getContent();
    expect($page)->toContain('data-account="email-error">'.e(__('account.email.ended', [], 'en')))
        ->and($page)->toContain('class="chip chip-wait"')
        ->and(session()->has(AccountEmailPage::CONFIRM))->toBeFalse();
});

it('asks a visitor who is not signed in to sign in', function () {
    $this->get('/en/account/email')->assertRedirect(route('citizen.sign-in'));
    $this->post('/en/account/email', ['code' => '123456'])->assertRedirect(route('citizen.sign-in'));
    $this->post('/en/account/email/code')->assertRedirect(route('citizen.sign-in'));

    expect(aepMails())->toBe([]);
});

it('hides all of an address but its first character and its domain', function (string $email, string $masked) {
    expect(AccountEmailPage::masked($email))->toBe($masked);
})->with([
    'a usual address' => ['filer.three@example.invalid', 'f•••@example.invalid'],
    'one character before the sign' => ['f@example.invalid', 'f•••@example.invalid'],
    'an Amharic name' => ['አበበ@example.invalid', 'አ•••@example.invalid'],
    'nothing before the sign' => ['@example.invalid', '•••'],
    'no sign' => ['not-an-address', '•••'],
]);
