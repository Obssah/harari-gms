<?php

use App\Actions\Citizen\AccountEmail;
use App\Actions\Citizen\AccountEmailChange;
use App\Actions\Citizen\AccountPassword;
use App\Actions\Citizen\AccountRegistration;
use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\PasswordReset;
use App\Actions\Citizen\PasswordSignIn;
use App\Actions\Citizen\PhoneSignIn;
use App\Domain\Identity\AccountSession;
use App\Domain\Identity\InvalidAccountField;
use App\Support\Crypto\VaultCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Changing a citizen account while signed in, part 2c (issue #1139;
| ADR-0046; threat model §20): another password, and another email
| address or none. The citizen site asks as gms_citizen. Synthetic people
| only; every test is rolled back.
*/

const ACH_PHONE = '+251911000831';
const ACH_EMAIL = 'filer.change@example.invalid';
const ACH_NEW_EMAIL = 'filer.moved@example.invalid';
const ACH_NAME = 'Synthetic Filer';
const ACH_WORDS = 'four synthetic test words';
const ACH_NEW_WORDS = 'another set of test words';
const ACH_NOT_WORDS = 'not the right words';
const ACH_NO_ACCOUNT = '01939a5e-0000-7000-8000-000000000000';

beforeEach(function () {
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as $role ('owner' for none) in a savepoint, then goes back to gms_citizen. */
function achAs(string $role, Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return DB::transaction(function () use ($role, $callback): mixed {
            if ($role !== 'owner') {
                DB::statement("SET LOCAL ROLE {$role}");
            }

            return $callback();
        });
    } finally {
        DB::statement('RESET ROLE');
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

function achRegister(?string $email = ACH_EMAIL): AccountSession
{
    return app(AccountRegistration::class)->register(ACH_NAME, ACH_PHONE, $email, ACH_WORDS, 'en');
}

/** The code of a mail, opened before it is sent, as the sender would. */
function achCode(string $mail): string
{
    $row = achAs('owner', fn (): object => DB::selectOne('SELECT * FROM identity.account_mails WHERE id = ?', [$mail]));

    return app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.account_mails')['code_enc'];
}

/** Confirms the account's address, as the citizen would. */
function achConfirm(AccountSession $session): void
{
    $mail = app(AccountEmail::class)->sendCode($session->token, 'en');
    app(AccountEmail::class)->confirm($session->token, $mail, achCode($mail));
}

/** An account whose address is confirmed. */
function achConfirmed(): AccountSession
{
    $session = achRegister();
    achConfirm($session);

    return $session;
}

/** An account made by a code by SMS, as the sender would read it: it has no password. */
function achCodeAccount(): AccountSession
{
    $challenge = app(PhoneSignIn::class)->start(ACH_PHONE, 'en');
    $row = achAs('owner', fn (): object => DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]));
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];

    return app(PhoneSignIn::class)->verify($challenge, $code);
}

function achAccount(string $accountId): object
{
    return achAs('owner', fn (): object => DB::selectOne('SELECT * FROM identity.citizen_accounts WHERE id = ?', [$accountId]));
}

/** @return list<object> every mail, oldest first */
function achMails(): array
{
    return achAs('owner', fn (): array => DB::select('SELECT * FROM identity.account_mails ORDER BY requested_at, id'));
}

/** @return list<array{0: string, 1: array<string, mixed>}> the audit events about the account, oldest first */
function achAudit(string $accountId): array
{
    return achAs('owner', fn (): array => array_map(
        fn (object $row): array => [$row->action, json_decode($row->data, true)],
        DB::select('SELECT action, data FROM audit.events WHERE subject = ? ORDER BY id', ['identity.citizen_accounts:'.$accountId]),
    ));
}

/** Lifts the wait after wrong tries, as time would. */
function achEndPause(string $accountId): void
{
    achAs('owner', fn () => DB::update('UPDATE identity.citizen_accounts SET paused_until = NULL WHERE id = ?', [$accountId]));
}

/** Moves every mail back by $interval, past the guard (rolled back with the test). */
function achBackdate(string $interval): void
{
    achAs('owner', function () use ($interval) {
        DB::statement('ALTER TABLE identity.account_mails DISABLE TRIGGER guard_account_mail');
        DB::update('UPDATE identity.account_mails SET requested_at = requested_at - ?::interval', [$interval]);
        DB::statement('ALTER TABLE identity.account_mails ENABLE TRIGGER guard_account_mail');
    });
}

it('changes the password after the current one, ends every sign-in and tells the confirmed address', function () {
    $session = achConfirmed();
    $second = app(PasswordSignIn::class)->signIn(ACH_PHONE, ACH_WORDS);
    $before = achAccount($session->accountId);
    $passwords = app(AccountPassword::class);

    expect($passwords->has($session->token))->toBeTrue()
        ->and($passwords->change($session->token, ACH_WORDS, ACH_NEW_WORDS, 'am'))->toBe(AccountPassword::CHANGED);

    $after = achAccount($session->accountId);
    $mails = achMails();
    $notice = $mails[count($mails) - 1];
    expect($after->password_hash)->not->toBe($before->password_hash)
        ->and($after->password_hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and($after->password_salt)->not->toBe($before->password_salt)
        ->and(app(AccountSessions::class)->check($session->token))->toBeNull()
        ->and(app(AccountSessions::class)->check($second->token))->toBeNull()
        ->and([$notice->purpose, $notice->locale, $notice->code_hash, $notice->email_lookup])->toBe(['password_changed', 'am', null, $after->email_lookup])
        ->and(array_slice(achAudit($session->accountId), -1))->toBe([['citizen_account.password_changed', ['first' => false]]])
        ->and($passwords->change($session->token, ACH_NEW_WORDS, ACH_WORDS, 'en'))->toBe(AccountPassword::ENDED)
        ->and(app(PasswordSignIn::class)->signIn(ACH_PHONE, ACH_WORDS))->toBeNull()
        ->and(app(PasswordSignIn::class)->signIn(ACH_PHONE, ACH_NEW_WORDS))->toBeInstanceOf(AccountSession::class);
});

it('queues no notice for an account with no address, or one that is not confirmed', function (?string $email) {
    $session = achRegister($email);
    $mails = count(achMails());

    expect(app(AccountPassword::class)->change($session->token, ACH_WORDS, ACH_NEW_WORDS, 'en'))->toBe(AccountPassword::CHANGED)
        ->and(achMails())->toHaveCount($mails);
})->with([
    'no address' => [null],
    'an address nobody confirmed' => [ACH_EMAIL],
]);

it('counts a wrong current password as sign-in does, pauses at the fifth and keeps the password', function () {
    $session = achRegister();
    $passwords = app(AccountPassword::class);

    foreach (range(1, 4) as $try) {
        expect($passwords->change($session->token, ACH_NOT_WORDS, ACH_NEW_WORDS, 'en'))->toBe(AccountPassword::WRONG);
    }
    $row = achAccount($session->accountId);
    expect([$row->wrong_tries, $row->paused_until])->toBe([4, null])
        ->and($passwords->change($session->token, ACH_NOT_WORDS, ACH_NEW_WORDS, 'en'))->toBe(AccountPassword::WRONG);

    $row = achAccount($session->accountId);
    expect($row->wrong_tries)->toBe(5)
        ->and($row->paused_until)->not->toBeNull()
        ->and(array_slice(achAudit($session->accountId), -1))->toBe([['citizen_password.wrong', ['tries' => 5, 'paused' => true, 'signed_in' => true]]])
        // Paused: the right password is not even compared, here or at sign-in; the sign-in itself stays.
        ->and($passwords->change($session->token, ACH_WORDS, ACH_NEW_WORDS, 'en'))->toBe(AccountPassword::PAUSED)
        ->and(app(AccountEmailChange::class)->change($session->token, ACH_WORDS, ACH_NEW_EMAIL))->toBe(AccountEmailChange::PAUSED)
        ->and(app(PasswordSignIn::class)->signIn(ACH_PHONE, ACH_WORDS))->toBeNull()
        ->and(app(AccountSessions::class)->check($session->token))->not->toBeNull()
        ->and(achAccount($session->accountId)->wrong_tries)->toBe(5);

    achEndPause($session->accountId);
    expect($passwords->change($session->token, ACH_WORDS, ACH_NEW_WORDS, 'en'))->toBe(AccountPassword::CHANGED)
        ->and(achAccount($session->accountId)->wrong_tries)->toBe(0);
});

it('counts nothing when no current password was typed, and tries nothing for a new one that cannot be used', function () {
    $session = achRegister();
    $passwords = app(AccountPassword::class);

    expect($passwords->change($session->token, '', ACH_NEW_WORDS, 'en'))->toBe(AccountPassword::WRONG)
        ->and($passwords->change($session->token, null, ACH_NEW_WORDS, 'en'))->toBe(AccountPassword::WRONG)
        ->and($passwords->change($session->token, str_repeat('a', 513), ACH_NEW_WORDS, 'en'))->toBe(AccountPassword::WRONG)
        ->and(fn () => $passwords->change($session->token, ACH_NOT_WORDS, 'short', 'en'))->toThrow(InvalidAccountField::class)
        ->and(fn () => $passwords->change($session->token, ACH_NOT_WORDS, 'password123', 'en'))->toThrow(InvalidAccountField::class)
        ->and(fn () => $passwords->change($session->token, ACH_NOT_WORDS, ACH_NEW_WORDS, 'xx'))->toThrow(InvalidArgumentException::class)
        ->and(achAccount($session->accountId)->wrong_tries)->toBe(0)
        ->and($passwords->change(null, ACH_WORDS, ACH_NEW_WORDS, 'en'))->toBe(AccountPassword::ENDED)
        ->and($passwords->change(str_repeat('0', 64), ACH_WORDS, ACH_NEW_WORDS, 'en'))->toBe(AccountPassword::ENDED)
        ->and(app(PasswordSignIn::class)->signIn(ACH_PHONE, ACH_WORDS))->toBeInstanceOf(AccountSession::class);
});

it('has the database refuse a missing current password, and a salt or an address that is not whole', function () {
    $session = achRegister();
    $hash = AccountSessions::hash($session->token);
    $salt = str_repeat('0', 32);
    $verifier = str_repeat('a', 64);

    expect(DB::transaction(fn () => DB::scalar('SELECT citizen.change_password(?, NULL, ?, ?, ?)', [$hash, $salt, $verifier, 'en'])))->toBe('wrong')
        ->and(DB::transaction(fn () => DB::scalar('SELECT citizen.set_account_email(?, NULL, NULL, NULL, NULL, NULL)', [$hash])))->toBe('wrong')
        ->and(achAccount($session->accountId)->wrong_tries)->toBe(2)
        ->and(fn () => DB::transaction(fn () => DB::scalar('SELECT citizen.change_password(?, ?, ?, ?, ?)', [$hash, $verifier, 'short', $verifier, 'en'])))->toThrow(QueryException::class, 'salt of 32 hex')
        ->and(fn () => DB::transaction(fn () => DB::scalar('SELECT citizen.change_password(?, ?, ?, ?, ?)', [$hash, $verifier, $salt, 'short', 'en'])))->toThrow(QueryException::class, 'salt of 32 hex')
        ->and(fn () => DB::transaction(fn () => DB::scalar('SELECT citizen.change_password(?, ?, ?, ?, ?)', [$hash, $verifier, $salt, $verifier, 'xx'])))->toThrow(QueryException::class, 'language of the site')
        ->and(fn () => DB::transaction(fn () => DB::scalar('SELECT citizen.set_account_email(?, ?, ?, NULL, NULL, NULL)', [$hash, $verifier, 'x'])))->toThrow(QueryException::class, 'or not at all')
        ->and(DB::transaction(fn () => DB::select('SELECT * FROM citizen.own_password(?)', [str_repeat('0', 64)])))->toBe([]);
});

it('lets an account made with a code set its first password, with nothing to ask', function () {
    $session = achCodeAccount();
    $passwords = app(AccountPassword::class);

    expect($passwords->has($session->token))->toBeFalse()
        ->and($passwords->change($session->token, null, ACH_WORDS, 'en'))->toBe(AccountPassword::CHANGED)
        ->and(app(AccountSessions::class)->check($session->token))->toBeNull()
        ->and(array_slice(achAudit($session->accountId), -1))->toBe([['citizen_account.password_changed', ['first' => true]]])
        ->and(achMails())->toBe([]);

    $again = app(PasswordSignIn::class)->signIn(ACH_PHONE, ACH_WORDS);
    expect($again)->toBeInstanceOf(AccountSession::class)
        ->and($passwords->has($again->token))->toBeTrue()
        // Now there is one, and it is asked.
        ->and($passwords->change($again->token, null, ACH_NEW_WORDS, 'en'))->toBe(AccountPassword::WRONG);
});

it('gives the account another address, not confirmed, after the current password', function () {
    $session = achConfirmed();
    $reset = app(PasswordReset::class)->start(ACH_PHONE, 'en');
    $code = achCode($reset);
    $changes = app(AccountEmailChange::class);
    $emails = app(AccountEmail::class);

    expect($changes->change($session->token, ACH_WORDS, ACH_NEW_EMAIL))->toBe(AccountEmailChange::SET)
        ->and($emails->show($session->token))->toBe(['email' => ACH_NEW_EMAIL, 'confirmed' => false]);

    $row = achAccount($session->accountId);
    expect(app(VaultCipher::class)->open($row->email_dek, ['email_sealed' => $row->email_sealed], VaultCipher::CONTACT_KEK, 'identity.citizen_accounts')['email_sealed'])->toBe(ACH_NEW_EMAIL)
        ->and($row->email_verified_at)->toBeNull()
        ->and(array_slice(achAudit($session->accountId), -1))->toBe([['citizen_account.email_changed', ['first' => false, 'was_confirmed' => true]]])
        ->and(json_encode(achAudit($session->accountId)))->not->toContain('filer.')
        // Neither address signs in now, and the code that went to the old one resets nothing.
        ->and(app(PasswordSignIn::class)->signIn(ACH_EMAIL, ACH_WORDS))->toBeNull()
        ->and(app(PasswordSignIn::class)->signIn(ACH_NEW_EMAIL, ACH_WORDS))->toBeNull()
        ->and(app(PasswordReset::class)->finish($reset, $code, ACH_NEW_WORDS))->toBeFalse()
        ->and(app(AccountSessions::class)->check($session->token))->not->toBeNull();

    achConfirm($session);
    expect($emails->show($session->token))->toBe(['email' => ACH_NEW_EMAIL, 'confirmed' => true])
        // A confirmed address is for a forgotten password only: it signs in nobody (ADR-0050; issue #1254).
        ->and(app(PasswordSignIn::class)->signIn(ACH_NEW_EMAIL, ACH_WORDS))->toBeNull()
        // The same address again, in any case, changes nothing: it stays confirmed.
        ->and($changes->change($session->token, ACH_WORDS, strtoupper(ACH_NEW_EMAIL)))->toBe(AccountEmailChange::SAME)
        ->and($emails->show($session->token))->toBe(['email' => ACH_NEW_EMAIL, 'confirmed' => true]);
});

it('removes the address, and then no password can be reset', function () {
    $session = achConfirmed();
    $changes = app(AccountEmailChange::class);

    expect($changes->change($session->token, ACH_WORDS, null))->toBe(AccountEmailChange::REMOVED);

    $row = achAccount($session->accountId);
    $mails = count(achMails());
    app(PasswordReset::class)->start(ACH_PHONE, 'en');
    expect([$row->email_lookup, $row->email_enc, $row->email_dek, $row->email_sealed, $row->email_verified_at])->toBe([null, null, null, null, null])
        ->and(app(AccountEmail::class)->show($session->token))->toBe(['email' => null, 'confirmed' => false])
        ->and(array_slice(achAudit($session->accountId), -1))->toBe([['citizen_account.email_removed', ['was_confirmed' => true]]])
        ->and(achMails())->toHaveCount($mails)
        ->and($changes->change($session->token, ACH_WORDS, null))->toBe(AccountEmailChange::SAME)
        ->and($changes->change($session->token, ACH_WORDS, ACH_EMAIL))->toBe(AccountEmailChange::SET)
        ->and(array_slice(achAudit($session->accountId), -1))->toBe([['citizen_account.email_changed', ['first' => true, 'was_confirmed' => false]]]);
});

it('asks the current password before the address changes, and counts a wrong one', function () {
    $session = achConfirmed();
    $changes = app(AccountEmailChange::class);

    expect($changes->change($session->token, ACH_NOT_WORDS, ACH_NEW_EMAIL))->toBe(AccountEmailChange::WRONG)
        ->and($changes->change($session->token, ACH_NOT_WORDS, null))->toBe(AccountEmailChange::WRONG)
        ->and(achAccount($session->accountId)->wrong_tries)->toBe(2)
        // Nothing typed, or an address that is none: nothing is tried.
        ->and($changes->change($session->token, '', ACH_NEW_EMAIL))->toBe(AccountEmailChange::WRONG)
        ->and($changes->change($session->token, null, null))->toBe(AccountEmailChange::WRONG)
        ->and(fn () => $changes->change($session->token, ACH_NOT_WORDS, 'not an address'))->toThrow(InvalidAccountField::class)
        ->and(achAccount($session->accountId)->wrong_tries)->toBe(2)
        ->and(app(AccountEmail::class)->show($session->token))->toBe(['email' => ACH_EMAIL, 'confirmed' => true])
        ->and($changes->change(null, ACH_WORDS, ACH_NEW_EMAIL))->toBe(AccountEmailChange::ENDED)
        ->and($changes->change(str_repeat('0', 64), ACH_WORDS, ACH_NEW_EMAIL))->toBe(AccountEmailChange::ENDED);
});

it('asks an account with no password for none before its address changes', function () {
    $session = achCodeAccount();

    expect(app(AccountEmailChange::class)->change($session->token, null, ACH_EMAIL))->toBe(AccountEmailChange::SET)
        ->and(app(AccountEmail::class)->show($session->token))->toBe(['email' => ACH_EMAIL, 'confirmed' => false]);
});

it('stops one account from sending codes to address after address', function () {
    $session = achRegister(null);
    $changes = app(AccountEmailChange::class);

    foreach (['one', 'two', 'three'] as $name) {
        expect($changes->change($session->token, ACH_WORDS, "filer.{$name}@example.invalid"))->toBe(AccountEmailChange::SET)
            ->and(app(AccountEmail::class)->sendCode($session->token, 'en'))->toBeString();
    }

    expect($changes->change($session->token, ACH_WORDS, 'filer.four@example.invalid'))->toBe(AccountEmailChange::LIMIT)
        ->and(app(AccountEmail::class)->show($session->token)['email'])->toBe('filer.three@example.invalid')
        ->and(array_slice(achAudit($session->accountId), -1))->toBe([['citizen_account.email_refused', []]])
        // One it already wrote to is no new address.
        ->and($changes->change($session->token, ACH_WORDS, 'filer.one@example.invalid'))->toBe(AccountEmailChange::SET);

    achBackdate('25 hours');
    expect($changes->change($session->token, ACH_WORDS, 'filer.four@example.invalid'))->toBe(AccountEmailChange::SET);
});

it('opens the new functions to the citizen site only, and the password check to no role', function () {
    $salt = str_repeat('0', 32);
    $verifier = str_repeat('a', 64);

    foreach (['gms_staff', 'gms_worker'] as $role) {
        expect(fn () => achAs($role, fn () => DB::select("SELECT * FROM citizen.own_password('x')")))->toThrow(QueryException::class, 'permission denied')
            ->and(fn () => achAs($role, fn () => DB::select("SELECT citizen.change_password('x', 'x', ?, ?, 'en')", [$salt, $verifier])))->toThrow(QueryException::class, 'permission denied')
            ->and(fn () => achAs($role, fn () => DB::select("SELECT citizen.set_account_email('x', 'x', NULL, NULL, NULL, NULL)")))->toThrow(QueryException::class, 'permission denied');
    }
    foreach (['gms_citizen', 'gms_staff', 'gms_worker'] as $role) {
        expect(fn () => achAs($role, fn () => DB::select('SELECT identity.check_account_password(?::uuid, ?, now())', [ACH_NO_ACCOUNT, 'x'])))->toThrow(QueryException::class, 'permission denied');
    }
});
