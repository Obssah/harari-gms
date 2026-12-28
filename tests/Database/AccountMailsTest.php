<?php

use App\Actions\Citizen\AccountEmail;
use App\Actions\Citizen\AccountKeys;
use App\Actions\Citizen\AccountRegistration;
use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\PasswordReset;
use App\Actions\Citizen\PasswordSignIn;
use App\Actions\Citizen\PhoneSignIn;
use App\Actions\Messaging\SendAccountMails;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Domain\Identity\AccountSession;
use App\Domain\Identity\InvalidAccountField;
use App\Domain\Identity\MailCodeLimitReached;
use App\Domain\Identity\NotSignedIn;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\NoticeGateways;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The mails of a citizen account, part 2a (issue #1127; ADR-0046; threat
| model §14): the code that confirms its address, the code that resets a
| forgotten password, and the notice of a changed password. The citizen
| site asks as gms_citizen; the sender sends as gms_worker with a fake
| gateway. Synthetic people only; every test is rolled back.
*/

const ACM_PHONE = '+251911000801';
const ACM_OTHER = '+251711000802';
const ACM_EMAIL = 'Filer.Mail@example.invalid';
const ACM_NAME = 'Synthetic Filer';
const ACM_WORDS = 'four synthetic test words';
const ACM_NEW_WORDS = 'another set of test words';
const ACM_NO_MAIL = '01939a5e-0000-7000-8000-000000000000';

beforeEach(function () {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['sms', 'email'],
    ]);
    app()->forgetInstance(NoticeGateways::class);

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as $role ('owner' for none) in a savepoint, then goes back to gms_citizen. */
function acmAs(string $role, Closure $callback): mixed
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

function acmRegister(?string $email = ACM_EMAIL, string $phone = ACM_PHONE): AccountSession
{
    return app(AccountRegistration::class)->register(ACM_NAME, $phone, $email, ACM_WORDS, 'en');
}

/** An account whose address is confirmed, as the citizen would confirm it. */
function acmConfirmed(string $phone = ACM_PHONE, string $email = ACM_EMAIL): AccountSession
{
    $session = acmRegister($email, $phone);
    $mail = app(AccountEmail::class)->sendCode($session->token, 'en');
    app(AccountEmail::class)->confirm($session->token, $mail, acmCode($mail));

    return $session;
}

function acmMail(string $mail): ?object
{
    return acmAs('owner', fn (): ?object => DB::selectOne('SELECT * FROM identity.account_mails WHERE id = ?', [$mail]));
}

/** @return list<object> every mail, oldest first */
function acmMails(): array
{
    return acmAs('owner', fn (): array => DB::select('SELECT * FROM identity.account_mails ORDER BY requested_at, id'));
}

function acmAccount(string $accountId): object
{
    return acmAs('owner', fn (): object => DB::selectOne('SELECT * FROM identity.citizen_accounts WHERE id = ?', [$accountId]));
}

/** The code, opened before it is sent, as the sender would. */
function acmCode(string $mail): string
{
    $row = acmMail($mail);

    return app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.account_mails')['code_enc'];
}

/** A code that is not the mail's. */
function acmWrong(string $mail): string
{
    return sprintf('%06d', ((int) acmCode($mail) + 1) % 1_000_000);
}

/** @return array{claimed: int, sent: int, failed: int, skipped: int} */
function acmSend(int $limit = 50): array
{
    return acmAs('gms_worker', fn (): array => app(SendAccountMails::class)->handle($limit));
}

function acmGateway(): FakeNoticeGateway
{
    $gateway = app(NoticeGateways::class)->for('email');
    if (! $gateway instanceof FakeNoticeGateway) {
        throw new RuntimeException('Not the fake gateway.');
    }

    return $gateway;
}

/** @return list<string> the audit actions about $subject, oldest first */
function acmAudit(string $subject): array
{
    return acmAs('owner', fn (): array => array_column(
        DB::select('SELECT action FROM audit.events WHERE subject = ? ORDER BY id', [$subject]),
        'action',
    ));
}

/** Moves every mail, or one, back by $interval, past the guard (rolled back with the test). */
function acmBackdate(string $interval, ?string $mail = null): void
{
    acmAs('owner', function () use ($interval, $mail) {
        DB::statement('ALTER TABLE identity.account_mails DISABLE TRIGGER guard_account_mail');
        DB::update('UPDATE identity.account_mails SET requested_at = requested_at - ?::interval WHERE ?::uuid IS NULL OR id = ?::uuid', [$interval, $mail, $mail]);
        DB::statement('ALTER TABLE identity.account_mails ENABLE TRIGGER guard_account_mail');
    });
}

function acmPauseEmail(bool $paused): void
{
    acmAs('owner', fn () => DB::update("UPDATE config.channel_settings SET paused = ? WHERE channel = 'email'", [$paused]));
}

it('queues a code to the account\'s own address, sends it once, and confirms the address', function () {
    $session = acmRegister();
    $email = app(AccountEmail::class);
    expect($email->show($session->token))->toBe(['email' => ACM_EMAIL, 'confirmed' => false]);

    $mail = $email->sendCode($session->token, 'en');
    $code = acmCode($mail);
    $row = acmMail($mail);
    expect($row->purpose)->toBe('confirm')
        ->and($row->account_id)->toBe($session->accountId)
        ->and($row->email_lookup)->toBe(acmAccount($session->accountId)->email_lookup)
        ->and($row->code_hash)->not->toContain($code)
        ->and(acmSend())->toBe(['claimed' => 1, 'sent' => 1, 'failed' => 0, 'skipped' => 0]);

    $sent = acmGateway()->sent;
    $row = acmMail($mail);
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->to)->toBe(ACM_EMAIL)
        ->and($sent[0]->discreet)->toBeFalse()
        ->and($sent[0]->reference)->not->toBe($mail)
        ->and($sent[0]->subject)->toBe('Confirm your email address for Harari GMS')
        ->and($sent[0]->text)->toBe("Your code to confirm this email address for your Harari Public Grievance Portal account: {$code}\n\nIt works for 15 minutes. Never share it. No one from the office will ask you for it.\n\nIf you did not make an account, ignore this e-mail.")
        ->and($row->sent_at)->not->toBeNull()
        ->and([$row->wrapped_dek, $row->code_enc, $row->claimed_at, $row->given_up_at, $row->used_at])->toBe([null, null, null, null, null])
        ->and(acmSend())->toBe(['claimed' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0])
        ->and($email->confirm($session->token, $mail, ' '.substr($code, 0, 3).' '.substr($code, 3)))->toBe(AccountEmail::CONFIRMED)
        ->and($email->show($session->token))->toBe(['email' => ACM_EMAIL, 'confirmed' => true])
        ->and(acmAccount($session->accountId)->email_verified_at)->not->toBeNull()
        ->and(acmMail($mail)->used_at)->not->toBeNull()
        ->and(acmAudit('identity.account_mails:'.$mail))->toBe(['account_mail.requested', 'account_mail.sent'])
        ->and(acmAudit('identity.citizen_accounts:'.$session->accountId))->toBe(['citizen_account.created', 'citizen_account.email_confirmed'])
        ->and($email->confirm($session->token, $mail, $code))->toBe(AccountEmail::ENDED)
        ->and($email->sendCode($session->token, 'en'))->toBeNull();
});

it('lets no address sign in, confirmed or not: the number does (ADR-0050; issue #1254)', function () {
    $session = acmRegister();
    expect(app(PasswordSignIn::class)->signIn(ACM_EMAIL, ACM_WORDS))->toBeNull();

    $mail = app(AccountEmail::class)->sendCode($session->token, 'en');
    app(AccountEmail::class)->confirm($session->token, $mail, acmCode($mail));

    expect(app(PasswordSignIn::class)->signIn(ACM_EMAIL, ACM_WORDS))->toBeNull()
        ->and(app(PasswordSignIn::class)->signIn(ACM_PHONE, ACM_WORDS))->toBeInstanceOf(AccountSession::class);
});

it('counts a wrong code and ends the code at the fifth', function () {
    $session = acmRegister();
    $email = app(AccountEmail::class);
    $mail = $email->sendCode($session->token, 'en');
    $code = acmCode($mail);
    $wrong = acmWrong($mail);

    foreach (range(1, 5) as $try) {
        expect($email->confirm($session->token, $mail, $wrong))->toBe(AccountEmail::WRONG)
            ->and(acmMail($mail)->wrong_tries)->toBe($try);
    }
    $row = acmMail($mail);

    expect($email->confirm($session->token, $mail, $code))->toBe(AccountEmail::ENDED)
        ->and([$row->wrapped_dek, $row->code_enc, $row->used_at])->toBe([null, null, null])
        ->and($row->given_up_at)->not->toBeNull()
        ->and($email->show($session->token)['confirmed'])->toBeFalse()
        ->and(acmSend()['claimed'])->toBe(0)
        ->and(acmAudit('identity.account_mails:'.$mail))->toHaveCount(6);
});

it('does not count a code that is not six digits', function (string $typed) {
    $session = acmRegister();
    $mail = app(AccountEmail::class)->sendCode($session->token, 'en');

    expect(fn () => app(AccountEmail::class)->confirm($session->token, $mail, $typed))->toThrow(InvalidArgumentException::class)
        ->and(acmMail($mail)->wrong_tries)->toBe(0);
})->with(['12345', '1234567', 'abcdef', '']);

it('ends a code after 15 minutes, with another sign-in, or for another account', function () {
    $session = acmRegister();
    $email = app(AccountEmail::class);
    $mail = $email->sendCode($session->token, 'en');
    $code = acmCode($mail);
    $other = acmRegister('other.mail@example.invalid', ACM_OTHER);

    expect($email->confirm($other->token, $mail, $code))->toBe(AccountEmail::ENDED)
        ->and($email->confirm(null, $mail, $code))->toBe(AccountEmail::ENDED)
        ->and($email->confirm($session->token, 'not-a-mail', $code))->toBe(AccountEmail::ENDED)
        ->and($email->confirm($session->token, ACM_NO_MAIL, $code))->toBe(AccountEmail::ENDED)
        ->and(acmMail($mail)->wrong_tries)->toBe(0);

    acmBackdate('15 minutes 1 second', $mail);

    expect($email->confirm($session->token, $mail, $code))->toBe(AccountEmail::ENDED)
        ->and($email->show($session->token)['confirmed'])->toBeFalse();
});

it('has nothing to confirm without an address, and asks for a sign-in', function () {
    $session = acmRegister(null);
    $email = app(AccountEmail::class);

    expect($email->show($session->token))->toBe(['email' => null, 'confirmed' => false])
        ->and($email->sendCode($session->token, 'en'))->toBeNull()
        ->and(acmMails())->toBe([])
        ->and(fn () => $email->show(null))->toThrow(NotSignedIn::class)
        ->and(fn () => $email->sendCode(str_repeat('a', 64), 'en'))->toThrow(NotSignedIn::class)
        ->and(fn () => $email->sendCode($session->token, 'fr'))->toThrow(InvalidArgumentException::class);
});

it('sends 3 codes an hour and 10 a day to one address, whoever asks', function () {
    $session = acmRegister();
    $other = acmRegister(strtoupper(ACM_EMAIL), ACM_OTHER);
    $email = app(AccountEmail::class);

    $email->sendCode($session->token, 'en');
    $email->sendCode($other->token, 'en');
    $email->sendCode($session->token, 'en');
    expect(fn () => $email->sendCode($other->token, 'en'))->toThrow(MailCodeLimitReached::class);

    foreach (range(1, 2) as $hour) {
        acmBackdate('61 minutes');
        foreach (range(1, 3) as $n) {
            $email->sendCode($session->token, 'en');
        }
    }
    acmBackdate('61 minutes');
    $email->sendCode($session->token, 'en');

    expect(acmMails())->toHaveCount(10)
        ->and(fn () => $email->sendCode($session->token, 'en'))->toThrow(MailCodeLimitReached::class);

    acmBackdate('21 hours');
    expect($email->sendCode($session->token, 'en'))->toBeString();
});

it('gives a confirmed address to one account only', function () {
    $first = acmRegister();
    $second = acmRegister(ACM_EMAIL, ACM_OTHER);
    $email = app(AccountEmail::class);
    $mailFirst = $email->sendCode($first->token, 'en');
    $mailSecond = $email->sendCode($second->token, 'en');
    $codeSecond = acmCode($mailSecond);

    expect($email->confirm($first->token, $mailFirst, acmCode($mailFirst)))->toBe(AccountEmail::CONFIRMED)
        ->and($email->confirm($second->token, $mailSecond, $codeSecond))->toBe(AccountEmail::TAKEN)
        ->and($email->show($second->token))->toBe(['email' => ACM_EMAIL, 'confirmed' => false])
        ->and(acmAudit('identity.citizen_accounts:'.$second->accountId))->toBe(['citizen_account.created', 'citizen_account.email_taken'])
        ->and($email->confirm($second->token, $mailSecond, $codeSecond))->toBe(AccountEmail::ENDED);
});

it('resets a forgotten password with a code sent to the confirmed address', function () {
    $session = acmConfirmed();
    $reset = app(PasswordReset::class);

    $mail = $reset->start('0911 000 801', 'en');
    $code = acmCode($mail);
    expect(acmMail($mail)->purpose)->toBe('reset');
    acmSend();
    $sent = acmGateway()->sent;

    expect(end($sent)->to)->toBe(ACM_EMAIL)
        ->and(end($sent)->subject)->toBe('Your Harari GMS password reset code')
        ->and(end($sent)->text)->toBe("Your code to choose a new password for your Harari Public Grievance Portal account: {$code}\n\nIt works for 15 minutes. Never share it. No one from the office will ask you for it.\n\nIf you did not ask for this, ignore this e-mail. Your password stays as it is.")
        ->and($reset->finish($mail, $code, ACM_NEW_WORDS))->toBeTrue()
        ->and(app(AccountSessions::class)->check($session->token))->toBeNull()
        ->and(app(PasswordSignIn::class)->signIn(ACM_PHONE, ACM_WORDS))->toBeNull()
        ->and(app(PasswordSignIn::class)->signIn(ACM_PHONE, ACM_NEW_WORDS))->toBeInstanceOf(AccountSession::class)
        ->and(app(PasswordSignIn::class)->signIn(ACM_EMAIL, ACM_NEW_WORDS))->toBeNull()
        ->and($reset->finish($mail, $code, ACM_WORDS))->toBeFalse()
        ->and(acmAudit('identity.citizen_accounts:'.$session->accountId))->toContain('citizen_account.password_reset');

    $notice = acmMails()[2];
    expect($notice->purpose)->toBe('password_changed')
        ->and([$notice->code_hash, $notice->wrapped_dek, $notice->code_enc])->toBe([null, null, null])
        ->and(acmSend())->toBe(['claimed' => 1, 'sent' => 1, 'failed' => 0, 'skipped' => 0]);

    $sent = acmGateway()->sent;
    expect(end($sent)->to)->toBe(ACM_EMAIL)
        ->and(end($sent)->subject)->toBe('Your Harari GMS password was changed')
        ->and(end($sent)->text)->toStartWith('The password of your Harari Public Grievance Portal account was just changed')
        ->and(end($sent)->text)->not->toContain($code)
        ->and(acmMail($notice->id)->sent_at)->not->toBeNull();
});

it('finds the account by its number only, never by its address, even a confirmed one (ADR-0050; issue #1254)', function () {
    acmConfirmed();
    $byAddress = app(PasswordReset::class)->start('FILER.MAIL@example.invalid', 'am');
    $byNumber = app(PasswordReset::class)->start('0911 000 801', 'am');

    expect($byAddress)->toMatch('/^[0-9a-f-]{36}$/')
        ->and(acmMail($byAddress))->toBeNull()
        ->and(acmMail($byNumber)?->purpose)->toBe('reset')
        ->and(acmMail($byNumber)->locale)->toBe('am');
});

it('refuses a reset asked of the database by an address, even a confirmed one (ADR-0050; issue #1257)', function () {
    acmConfirmed();
    $byAddress = app(AccountKeys::class)->email(ACM_EMAIL);

    expect(fn () => DB::transaction(fn () => DB::select(
        "SELECT citizen.start_password_reset(?::uuid, 'email', ?, 'en', 'x', 'x', 'x')",
        [ACM_NO_MAIL, $byAddress],
    )))->toThrow(QueryException::class, '22023')
        ->and(acmMails())->toHaveCount(1)
        ->and(acmMails()[0]->purpose)->toBe('confirm');
});

it('answers the same and sends nothing when no account can be reset', function (string $login) {
    acmRegister();
    acmRegister(null, ACM_OTHER);
    $mail = app(PasswordReset::class)->start($login, 'en');

    expect($mail)->toMatch('/^[0-9a-f-]{36}$/')
        ->and(acmMails())->toBe([])
        ->and(app(PasswordReset::class)->finish($mail, '123456', ACM_NEW_WORDS))->toBeFalse()
        ->and(app(PasswordSignIn::class)->signIn(ACM_PHONE, ACM_WORDS))->toBeInstanceOf(AccountSession::class);
})->with([
    'a number whose address is not confirmed' => ACM_PHONE,
    'an address that is not confirmed' => ACM_EMAIL,
    'a number with no address' => ACM_OTHER,
    'a number with no account' => '+251911000899',
    'an address with no account' => 'nobody@example.invalid',
    'neither a number nor an address' => 'not a login',
]);

it('counts a wrong reset code, ends the code at the fifth, and keeps the password', function () {
    acmConfirmed();
    $reset = app(PasswordReset::class);
    $mail = $reset->start(ACM_PHONE, 'en');
    $code = acmCode($mail);
    $wrong = acmWrong($mail);

    foreach (range(1, 5) as $try) {
        expect($reset->finish($mail, $wrong, ACM_NEW_WORDS))->toBeFalse()
            ->and(acmMail($mail)->wrong_tries)->toBe($try);
    }

    expect($reset->finish($mail, $code, ACM_NEW_WORDS))->toBeFalse()
        ->and(app(PasswordSignIn::class)->signIn(ACM_PHONE, ACM_NEW_WORDS))->toBeNull()
        ->and(app(PasswordSignIn::class)->signIn(ACM_PHONE, ACM_WORDS))->toBeInstanceOf(AccountSession::class);
});

it('tries no code for a new password that cannot be used, or a code that is not six digits', function () {
    acmConfirmed();
    $reset = app(PasswordReset::class);
    $mail = $reset->start(ACM_PHONE, 'en');
    $code = acmCode($mail);

    expect(fn () => $reset->finish($mail, $code, 'short'))->toThrow(InvalidAccountField::class)
        ->and(fn () => $reset->finish($mail, '12345', ACM_NEW_WORDS))->toThrow(InvalidArgumentException::class)
        ->and(acmMail($mail)->wrong_tries)->toBe(0)
        ->and(acmMail($mail)->used_at)->toBeNull()
        ->and($reset->finish('not-a-mail', $code, ACM_NEW_WORDS))->toBeFalse();

    acmBackdate('15 minutes 1 second', $mail);
    expect($reset->finish($mail, $code, ACM_NEW_WORDS))->toBeFalse();
});

it('does not take a confirmation code for a reset, nor a reset code to confirm', function () {
    $session = acmRegister();
    $confirm = app(AccountEmail::class)->sendCode($session->token, 'en');
    $code = acmCode($confirm);

    expect(app(PasswordReset::class)->finish($confirm, $code, ACM_NEW_WORDS))->toBeFalse()
        ->and(acmMail($confirm)->wrong_tries)->toBe(0)
        ->and(app(AccountEmail::class)->confirm($session->token, $confirm, $code))->toBe(AccountEmail::CONFIRMED);

    $reset = app(PasswordReset::class)->start(ACM_PHONE, 'en');
    expect(app(AccountEmail::class)->confirm($session->token, $reset, acmCode($reset)))->toBe(AccountEmail::ENDED);
});

it('lifts the wait after wrong passwords once the password is reset', function () {
    acmConfirmed();
    foreach (range(1, 5) as $try) {
        app(PasswordSignIn::class)->signIn(ACM_PHONE, 'not the right words');
    }
    expect(app(PasswordSignIn::class)->signIn(ACM_PHONE, ACM_WORDS))->toBeNull();

    $mail = app(PasswordReset::class)->start(ACM_PHONE, 'en');
    app(PasswordReset::class)->finish($mail, acmCode($mail), ACM_NEW_WORDS);

    $session = app(PasswordSignIn::class)->signIn(ACM_PHONE, ACM_NEW_WORDS);
    expect($session)->toBeInstanceOf(AccountSession::class)
        ->and($session->failedTries)->toBe(0);
});

it('refuses a fourth reset code in an hour without saying so', function () {
    $session = acmConfirmed();
    $reset = app(PasswordReset::class);
    $reset->start(ACM_PHONE, 'en');
    $reset->start('0911 000 801', 'en');
    $refused = $reset->start(ACM_PHONE, 'en');

    expect($refused)->toMatch('/^[0-9a-f-]{36}$/')
        ->and(acmMail($refused))->toBeNull()
        ->and(acmMails())->toHaveCount(3)
        ->and(acmAudit('identity.citizen_accounts:'.$session->accountId))->toContain('account_mail.refused');
});

it('promises no code while email is paused', function () {
    $session = acmRegister();
    acmPauseEmail(true);

    expect(fn () => app(AccountEmail::class)->sendCode($session->token, 'en'))->toThrow(ChannelPaused::class)
        ->and(fn () => app(PasswordReset::class)->start(ACM_PHONE, 'en'))->toThrow(ChannelPaused::class)
        ->and(acmMails())->toBe([]);

    acmPauseEmail(false);
    expect(app(AccountEmail::class)->sendCode($session->token, 'en'))->toBeString();
});

it('writes the mail in the language it was asked in, down the usual fallback', function () {
    $session = acmRegister();
    foreach (['am', 'har', 'om'] as $locale) {
        app(AccountEmail::class)->sendCode($session->token, $locale);
    }
    acmSend();

    expect(array_map(fn ($message): string => $message->subject, acmGateway()->sent))->toBe([
        'ለሐረሪ GMS የኢሜይል አድራሻዎን ያረጋግጡ',
        'ለሐረሪ GMS የኢሜይል አድራሻዎን ያረጋግጡ',
        'Confirm your email address for Harari GMS',
    ])->and(acmGateway()->sent[0]->text)->toStartWith('ለሐረሪ የሕዝብ ቅሬታ ማቅረቢያ መድረክ መለያዎ');
});

it('gives up a mail that could not be sent, or was not sent in its 15 minutes', function () {
    $session = acmRegister();
    $email = app(AccountEmail::class);
    $failed = $email->sendCode($session->token, 'en');
    $code = acmCode($failed);
    acmGateway()->answers = [DeliveryResult::failed('refused')];

    expect(acmSend())->toBe(['claimed' => 1, 'sent' => 0, 'failed' => 1, 'skipped' => 0]);
    $row = acmMail($failed);
    expect($row->given_up_at)->not->toBeNull()
        ->and([$row->sent_at, $row->wrapped_dek, $row->code_enc, $row->claimed_at])->toBe([null, null, null, null])
        ->and(acmAudit('identity.account_mails:'.$failed))->toBe(['account_mail.requested', 'account_mail.given_up'])
        ->and($email->confirm($session->token, $failed, $code))->toBe(AccountEmail::ENDED);

    $late = $email->sendCode($session->token, 'en');
    acmBackdate('15 minutes 1 second', $late);
    $row = acmMail($late);
    expect(acmSend())->toBe(['claimed' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0])
        ->and(acmMail($late)->given_up_at)->not->toBeNull()
        ->and(acmMail($late)->wrapped_dek)->toBeNull()
        ->and($row->wrapped_dek)->not->toBeNull();
});

it('gives up a mail once its account no longer has the address', function () {
    $session = acmRegister();
    $mail = app(AccountEmail::class)->sendCode($session->token, 'en');

    // The holder of the number takes the account back with a code by SMS; its address goes.
    $challenge = app(PhoneSignIn::class)->start(ACM_PHONE, 'en');
    $row = acmAs('owner', fn (): object => DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]));
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];
    app(PhoneSignIn::class)->verify($challenge, $code);

    expect(acmAccount($session->accountId)->email_lookup)->toBeNull()
        ->and(acmSend())->toBe(['claimed' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0])
        ->and(acmGateway()->sent)->toBe([])
        ->and(acmMail($mail)->given_up_at)->not->toBeNull();
});

it('takes back a claim left for a minute, and skips a code used meanwhile', function () {
    $session = acmRegister();
    $mail = app(AccountEmail::class)->sendCode($session->token, 'en');
    $claim = fn (): array => acmAs('gms_worker', fn (): array => DB::select('SELECT id FROM messaging.claim_account_mails(10)'));

    expect(array_column($claim(), 'id'))->toBe([$mail])
        ->and($claim())->toBe([]);

    acmAs('owner', fn () => DB::update("UPDATE identity.account_mails SET claimed_at = clock_timestamp() - interval '61 seconds' WHERE id = ?", [$mail]));
    expect(array_column($claim(), 'id'))->toBe([$mail]);

    app(AccountEmail::class)->confirm($session->token, $mail, acmCode($mail));

    expect(fn () => acmAs('gms_worker', fn () => DB::scalar('SELECT messaging.record_account_mail(?::uuid, true)', [$mail])))->toThrow(QueryException::class, 'not claimed')
        ->and(fn () => acmAs('gms_worker', fn () => DB::scalar('SELECT messaging.record_account_mail(?::uuid, true)', [ACM_NO_MAIL])))->toThrow(QueryException::class, 'not claimed');
});

it('waits while email is paused or has no gateway, and claims nothing', function () {
    $session = acmRegister();
    $mail = app(AccountEmail::class)->sendCode($session->token, 'en');

    acmPauseEmail(true);
    expect(fn () => acmSend())->toThrow(ChannelPaused::class);
    acmPauseEmail(false);

    config(['gms.notice_gateways' => ['sms' => 'fake', 'email' => null]]);
    app()->forgetInstance(NoticeGateways::class);
    expect(fn () => acmSend())->toThrow(GatewayNotConfigured::class)
        ->and(acmMail($mail)->claimed_at)->toBeNull();
});

it('sends from the command where email is enabled, and only there', function () {
    $session = acmRegister();
    app(AccountEmail::class)->sendCode($session->token, 'en');

    config(['gms.notice_channels' => ['sms']]);
    acmAs('gms_worker', fn () => $this->artisan('gms:account-mails-send')
        ->expectsOutput('This deployment sends no email; the account mails wait.')
        ->assertSuccessful()
        ->run());
    expect(acmGateway()->sent)->toBe([]);

    config(['gms.notice_channels' => ['email']]);
    acmAs('gms_worker', fn () => $this->artisan('gms:account-mails-send')
        ->expectsOutput('Account mails: claimed 1, sent 1, failed 0, skipped 0.')
        ->assertSuccessful()
        ->run());
    expect(acmGateway()->sent)->toHaveCount(1);
});

it('wipes old codes and deletes the mails older than 2 days, from the tidy command', function () {
    $session = acmRegister();
    $old = app(AccountEmail::class)->sendCode($session->token, 'en');
    $stale = app(AccountEmail::class)->sendCode($session->token, 'en');
    $fresh = app(AccountEmail::class)->sendCode($session->token, 'en');
    acmBackdate('2 days 1 minute', $old);
    acmBackdate('16 minutes', $stale);

    acmAs('gms_worker', fn () => $this->artisan('gms:otp-tidy')
        ->expectsOutput('Deleted 1 account mails older than 2 days.')
        ->assertSuccessful()
        ->run());

    expect(acmMail($old))->toBeNull()
        ->and(acmMail($stale)->wrapped_dek)->toBeNull()
        ->and(acmMail($stale)->given_up_at)->not->toBeNull()
        ->and(acmMail($fresh)->wrapped_dek)->not->toBeNull();
});

it('keeps what was asked, and keeps a mail for 2 days', function () {
    $session = acmRegister();
    $mail = app(AccountEmail::class)->sendCode($session->token, 'en');
    $asOwner = fn (string $sql) => acmAs('owner', fn () => DB::update($sql, [$mail]));

    expect(fn () => $asOwner("UPDATE identity.account_mails SET purpose = 'reset' WHERE id = ?"))->toThrow(QueryException::class, 'only sent, tried, used or wiped')
        ->and(fn () => $asOwner("UPDATE identity.account_mails SET code_hash = 'x' WHERE id = ?"))->toThrow(QueryException::class, 'only sent, tried, used or wiped')
        ->and(fn () => $asOwner("UPDATE identity.account_mails SET code_enc = 'x' WHERE id = ?"))->toThrow(QueryException::class, 'only sent, tried, used or wiped')
        ->and(fn () => $asOwner('DELETE FROM identity.account_mails WHERE id = ?'))->toThrow(QueryException::class, 'kept for 2 days');
});

it('opens the table to no role, and each function to its own role only', function () {
    foreach (['gms_citizen', 'gms_staff', 'gms_worker'] as $role) {
        expect(fn () => acmAs($role, fn () => DB::select('SELECT 1 FROM identity.account_mails')))->toThrow(QueryException::class, 'permission denied');
    }
    foreach (['gms_citizen', 'gms_staff'] as $role) {
        expect(fn () => acmAs($role, fn () => DB::select('SELECT * FROM messaging.claim_account_mails(1)')))->toThrow(QueryException::class, 'permission denied')
            ->and(fn () => acmAs($role, fn () => DB::select('SELECT messaging.record_account_mail(?::uuid, true)', [ACM_NO_MAIL])))->toThrow(QueryException::class, 'permission denied')
            ->and(fn () => acmAs($role, fn () => DB::select('SELECT identity.tidy_account_mails()')))->toThrow(QueryException::class, 'permission denied');
    }
    foreach (['gms_staff', 'gms_worker'] as $role) {
        expect(fn () => acmAs($role, fn () => DB::select('SELECT citizen.email_open()')))->toThrow(QueryException::class, 'permission denied')
            ->and(fn () => acmAs($role, fn () => DB::select("SELECT * FROM citizen.account_email('x')")))->toThrow(QueryException::class, 'permission denied')
            ->and(fn () => acmAs($role, fn () => DB::select("SELECT citizen.start_email_confirmation(?::uuid, 'x', 'en', 'x', 'x', 'x')", [ACM_NO_MAIL])))->toThrow(QueryException::class, 'permission denied')
            ->and(fn () => acmAs($role, fn () => DB::select("SELECT citizen.confirm_account_email(?::uuid, 'x', 'x')", [ACM_NO_MAIL])))->toThrow(QueryException::class, 'permission denied')
            ->and(fn () => acmAs($role, fn () => DB::select("SELECT citizen.start_password_reset(?::uuid, 'phone', 'x', 'en', 'x', 'x', 'x')", [ACM_NO_MAIL])))->toThrow(QueryException::class, 'permission denied')
            ->and(fn () => acmAs($role, fn () => DB::select("SELECT citizen.reset_password(?::uuid, 'x', ?, 'x')", [ACM_NO_MAIL, str_repeat('0', 32)])))->toThrow(QueryException::class, 'permission denied');
    }
    expect(fn () => acmAs('gms_citizen', fn () => DB::select('SELECT identity.account_mail_budget(?, now())', ['x'])))->toThrow(QueryException::class, 'permission denied');
});
