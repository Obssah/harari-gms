<?php

use App\Actions\Citizen\AccountKeys;
use App\Actions\Citizen\AccountName;
use App\Actions\Citizen\AccountRegistration;
use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\PasswordSignIn;
use App\Actions\Citizen\PhoneSignIn;
use App\Domain\Identity\AccountLimitReached;
use App\Domain\Identity\AccountSession;
use App\Domain\Identity\InvalidAccountField;
use App\Support\Auth\PasswordVerifier;
use App\Support\Crypto\FieldCipher;
use App\Support\Crypto\VaultCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Citizen accounts with a password, part 1 (issue #1118; ADR-0046; threat
| model §14; Q302): the rules the database keeps, as the citizen database
| role. The owner only reads what a test checks. Synthetic people only.
*/

const APW_PHONE = '+251911000701';
const APW_OTHER = '+251711000702';
const APW_EMAIL = 'Filer.One@example.invalid';
const APW_NAME = 'Synthetic Filer';
const APW_WORDS = 'four synthetic test words';

beforeEach(function () {
    // Every call runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $read as the owner of the test's transaction, then goes back to the citizen role. */
function apwOwner(Closure $read): mixed
{
    DB::statement('SET LOCAL ROLE NONE');
    try {
        return $read();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** The account row of a number, read past RLS. */
function apwAccount(string $phone = APW_PHONE): ?object
{
    $lookup = app(AccountKeys::class)->phone($phone);

    return apwOwner(fn () => DB::selectOne('SELECT * FROM identity.citizen_accounts WHERE phone_lookup = ?', [$lookup]));
}

function apwRegister(?string $email = null, string $phone = APW_PHONE, string $words = APW_WORDS): ?AccountSession
{
    return app(AccountRegistration::class)->register(APW_NAME, $phone, $email, $words, 'en');
}

function apwSignIn(string $login = APW_PHONE, string $words = APW_WORDS): ?AccountSession
{
    return app(PasswordSignIn::class)->signIn($login, $words);
}

/** The audit actions about accounts and passwords, in order. */
function apwAudit(): array
{
    return apwOwner(fn () => array_map(
        fn (object $row): array => [$row->action, json_decode($row->data, true)],
        DB::select("SELECT action, data FROM audit.events WHERE action LIKE 'citizen_account.%' OR action LIKE 'citizen_password.%' ORDER BY id"),
    ));
}

/** Signs in with a code by SMS, as the sender would read it. */
function apwCodeSignIn(string $phone = APW_PHONE): ?AccountSession
{
    $challenge = app(PhoneSignIn::class)->start($phone, 'en');
    $row = apwOwner(fn () => DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]));
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];

    return app(PhoneSignIn::class)->verify($challenge, $code);
}

it('makes an account with a name, a number and a password, signed in at once, the number not proved', function () {
    $session = apwRegister();
    $row = apwAccount();

    expect($session)->toBeInstanceOf(AccountSession::class)
        ->and($session->failedTries)->toBe(0)
        ->and(app(AccountSessions::class)->check($session->token)?->accountId)->toBe($row->id)
        ->and($row->id)->toBe($session->accountId)
        ->and($row->kind)->toBe('phone')
        ->and($row->preferred_locale)->toBe('en')
        ->and($row->phone_verified_at)->toBeNull()
        ->and(property_exists($row, 'password_set_at'))->toBeFalse()
        ->and($row->password_salt)->toMatch('/^[0-9a-f]{32}$/')
        ->and($row->password_hash)->toBe(hash('sha256', app(PasswordVerifier::class)->derive(APW_WORDS, $row->password_salt)))
        ->and($row->wrong_tries)->toBe(0)
        ->and([$row->email_lookup, $row->email_enc, $row->email_dek, $row->email_sealed, $row->email_verified_at])->toBe([null, null, null, null, null])
        ->and(app(FieldCipher::class)->decrypt($row->phone_enc, 'identity.citizen_accounts.phone_enc'))->toBe(APW_PHONE)
        ->and(app(AccountName::class)->show($session->token))->toBe(APW_NAME)
        ->and(apwAudit())->toBe([['citizen_account.created', ['by' => 'password', 'kind' => 'phone', 'email' => false]]]);
});

it('keeps an email address sealed twice and not confirmed', function () {
    apwRegister(APW_EMAIL);
    $row = apwAccount();

    expect($row->email_verified_at)->toBeNull()
        ->and($row->email_lookup)->toBe(app(AccountKeys::class)->email('filer.one@EXAMPLE.invalid'))
        ->and(app(FieldCipher::class)->decrypt($row->email_enc, 'identity.citizen_accounts.email_enc'))->toBe(APW_EMAIL)
        ->and(app(VaultCipher::class)->open($row->email_dek, ['email_sealed' => $row->email_sealed], VaultCipher::CONTACT_KEK, 'identity.citizen_accounts')['email_sealed'])->toBe(APW_EMAIL)
        ->and(apwAudit()[0][1]['email'])->toBeTrue();
});

it('keeps the password, the name, the number and the address in no readable form', function () {
    apwRegister(APW_EMAIL);
    apwSignIn(APW_PHONE, 'a wrong synthetic guess');
    $row = apwAccount();
    $verifier = app(PasswordVerifier::class)->derive(APW_WORDS, $row->password_salt);

    $kept = apwOwner(fn () => (string) json_encode([
        DB::select('SELECT * FROM identity.citizen_accounts'),
        DB::select('SELECT * FROM identity.citizen_sign_ins'),
        DB::select("SELECT action, subject, data FROM audit.events WHERE action LIKE 'citizen_%'"),
    ]));

    expect($kept)->not->toContain(APW_WORDS)
        ->and($kept)->not->toContain($verifier)
        ->and($kept)->not->toContain(hash('sha256', APW_WORDS))
        ->and($kept)->not->toContain('911000701')
        ->and($kept)->not->toContain(hash('sha256', APW_PHONE))
        ->and(strtolower($kept))->not->toContain('filer.one')
        ->and($kept)->not->toContain(APW_NAME);
});

it('makes no second account for a number', function () {
    $first = apwRegister();

    expect(apwRegister(null, '0911 000 701', 'other synthetic test words'))->toBeNull()
        ->and(apwOwner(fn () => DB::scalar('SELECT count(*) FROM identity.citizen_accounts')))->toBe(1)
        ->and(apwSignIn()?->accountId)->toBe($first->accountId)
        ->and(apwSignIn(APW_PHONE, 'other synthetic test words'))->toBeNull();
});

it('refuses what cannot be an account, naming the field and nothing typed', function (array $typed, string $field) {
    $typed += ['name' => APW_NAME, 'phone' => APW_PHONE, 'email' => null, 'words' => APW_WORDS, 'locale' => 'en'];

    try {
        app(AccountRegistration::class)->register($typed['name'], $typed['phone'], $typed['email'], $typed['words'], $typed['locale']);
        $thrown = null;
    } catch (InvalidAccountField $e) {
        $thrown = $e;
    }

    expect($thrown?->field)->toBe($field)
        ->and($thrown?->getMessage())->toBe("The account's {$field} cannot be used.")
        ->and(apwAccount())->toBeNull();
})->with([
    'no name' => [['name' => '   '], 'name'],
    'a name with a control character' => [['name' => "Synthetic\u{0007}Filer"], 'name'],
    'a name of 101 letters' => [['name' => str_repeat('a', 101)], 'name'],
    'a foreign number' => [['phone' => '+12025550123'], 'phone'],
    'a landline' => [['phone' => '0251112233'], 'phone'],
    'not an address' => [['email' => 'filer.one.example.invalid'], 'email'],
    '7 characters' => [['words' => 'seven77'], 'password'],
    '129 characters' => [['words' => str_repeat('a', 129)], 'password'],
    'a breached password' => [['words' => 'password123'], 'password'],
    'a breached password in capitals' => [['words' => 'PASSWORD123'], 'password'],
    'not a language of the site' => [['locale' => 'fr'], 'locale'],
]);

it('takes any characters in a password, as typed', function () {
    apwRegister(null, APW_PHONE, ' የይለፍ ቃል with spaces ');

    expect(apwSignIn(APW_PHONE, ' የይለፍ ቃል with spaces '))->toBeInstanceOf(AccountSession::class)
        ->and(apwSignIn(APW_PHONE, 'የይለፍ ቃል with spaces'))->toBeNull();
});

it('signs in with the number as typed and the right password', function () {
    $made = apwRegister();
    $session = apwSignIn('0911 000 701');

    expect($session)->toBeInstanceOf(AccountSession::class)
        ->and($session->accountId)->toBe($made->accountId)
        ->and($session->token)->not->toBe($made->token)
        ->and($session->failedTries)->toBe(0)
        ->and(app(AccountSessions::class)->check($session->token)?->accountId)->toBe($made->accountId)
        ->and(app(AccountSessions::class)->check($made->token))->not->toBeNull();
});

it('counts wrong passwords, and tells the next right one how many there were', function () {
    apwRegister();

    expect(apwSignIn(APW_PHONE, 'a wrong synthetic guess'))->toBeNull()
        ->and(apwSignIn(APW_PHONE, 'another wrong guess'))->toBeNull()
        ->and(apwAccount()->wrong_tries)->toBe(2)
        ->and(apwSignIn()?->failedTries)->toBe(2)
        ->and(apwAccount()->wrong_tries)->toBe(0)
        ->and(apwSignIn()?->failedTries)->toBe(0)
        ->and(array_slice(apwAudit(), 1))->toBe([
            ['citizen_password.wrong', ['tries' => 1, 'paused' => false]],
            ['citizen_password.wrong', ['tries' => 2, 'paused' => false]],
        ]);
});

it('answers alike for an unknown number, text that is no number, and an empty or over-long password', function () {
    apwRegister();

    expect(apwSignIn(APW_OTHER))->toBeNull()
        ->and(apwSignIn('not a number'))->toBeNull()
        ->and(apwSignIn('nobody@example.invalid'))->toBeNull()
        ->and(apwSignIn(APW_PHONE, ''))->toBeNull()
        ->and(apwSignIn(APW_PHONE, str_repeat('a', 513)))->toBeNull()
        ->and(apwAccount()->wrong_tries)->toBe(0)
        ->and(apwAudit())->toHaveCount(1);
});

it('pauses the account for 15 minutes after 5 wrong passwords, and the right one waits too', function () {
    apwRegister();
    foreach (range(1, 5) as $try) {
        expect(apwSignIn(APW_PHONE, "a wrong synthetic guess {$try}"))->toBeNull();
    }
    $paused = apwAccount();

    expect($paused->wrong_tries)->toBe(5)
        ->and(strtotime($paused->paused_until) - time())->toBeGreaterThan(14 * 60)->toBeLessThanOrEqual(15 * 60)
        ->and(apwSignIn())->toBeNull()
        ->and(apwSignIn(APW_PHONE, 'a sixth wrong guess'))->toBeNull()
        ->and(apwAccount()->wrong_tries)->toBe(5)
        ->and(apwAudit()[5])->toBe(['citizen_password.wrong', ['tries' => 5, 'paused' => true]])
        ->and(apwAudit())->toHaveCount(6);

    apwOwner(fn () => DB::update("UPDATE identity.citizen_accounts SET paused_until = clock_timestamp() - interval '1 second'"));

    expect(apwSignIn()?->failedTries)->toBe(5)
        ->and(apwAccount()->paused_until)->toBeNull();
});

it('never signs in by an email address, confirmed or not, and counts no wrong try for one (ADR-0050; issue #1254)', function () {
    apwRegister(APW_EMAIL);
    apwOwner(fn () => DB::update('UPDATE identity.citizen_accounts SET email_verified_at = clock_timestamp()'));

    expect(apwSignIn(APW_EMAIL))->toBeNull()
        ->and(apwSignIn('FILER.ONE@example.invalid'))->toBeNull()
        ->and(apwSignIn(APW_EMAIL, 'a wrong synthetic guess'))->toBeNull()
        // Wrong passwords against the address can no longer pause the account.
        ->and(apwAccount()->wrong_tries)->toBe(0)
        ->and(apwSignIn()?->accountId)->toBe(apwAccount()->id);
});

it('takes only a phone number in the database functions: an address gets no salt and is refused (ADR-0050; issue #1257)', function () {
    apwRegister(APW_EMAIL);
    apwOwner(fn () => DB::update('UPDATE identity.citizen_accounts SET email_verified_at = clock_timestamp()'));
    $keys = app(AccountKeys::class);
    $byAddress = $keys->email(APW_EMAIL);
    $salt = DB::scalar('SELECT citizen.password_salt(?, ?)', ['phone', $keys->phone(APW_PHONE)]);
    $verifier = app(PasswordVerifier::class)->derive(APW_WORDS, $salt);

    expect($salt)->toBeString()
        ->and(DB::scalar('SELECT citizen.password_salt(?, ?)', ['email', $byAddress]))->toBeNull()
        ->and(fn () => DB::transaction(fn () => DB::select(
            'SELECT * FROM citizen.sign_in_password(?, ?, ?, ?)',
            ['email', $byAddress, $verifier, str_repeat('a', 64)],
        )))->toThrow(QueryException::class, '22023')
        ->and(apwAccount()->wrong_tries)->toBe(0)
        ->and(apwSignIn()?->accountId)->toBe(apwAccount()->id);
});

it('lets two accounts name one address, and only one confirm it', function () {
    apwRegister(APW_EMAIL);
    apwRegister(APW_EMAIL, APW_OTHER);
    $other = apwAccount(APW_OTHER)->id;

    apwOwner(fn () => DB::update('UPDATE identity.citizen_accounts SET email_verified_at = clock_timestamp() WHERE id <> ?', [$other]));

    expect(fn () => apwOwner(fn () => DB::transaction(
        fn () => DB::update('UPDATE identity.citizen_accounts SET email_verified_at = clock_timestamp() WHERE id = ?', [$other]),
    )))->toThrow(QueryException::class, 'citizen_accounts_email_confirmed_key');
});

it('gives the account back to whoever proves the number with a code: the password, name and address go, the sign-ins end', function () {
    $made = apwRegister(APW_EMAIL);
    $before = apwAccount();

    $holder = apwCodeSignIn();
    $after = apwAccount();

    expect($holder?->accountId)->toBe($made->accountId)
        ->and($before->phone_verified_at)->toBeNull()
        ->and($after->phone_verified_at)->not->toBeNull()
        ->and([$after->password_hash, $after->password_salt, $after->display_name_enc])->toBe([null, null, null])
        ->and([$after->email_lookup, $after->email_enc, $after->email_dek, $after->email_sealed])->toBe([null, null, null, null])
        ->and(app(AccountSessions::class)->check($made->token))->toBeNull()
        ->and(app(AccountSessions::class)->check($holder->token))->not->toBeNull()
        ->and(apwSignIn())->toBeNull()
        ->and(array_column(apwAudit(), 0))->toBe(['citizen_account.created', 'citizen_account.taken_back']);
});

it('takes nothing from an account whose number a code already proved', function () {
    $first = apwCodeSignIn();
    app(AccountName::class)->set($first->token, APW_NAME);
    $proved = apwAccount()->phone_verified_at;

    $second = apwCodeSignIn();

    expect($proved)->not->toBeNull()
        ->and($second->accountId)->toBe($first->accountId)
        ->and(apwAccount()->phone_verified_at)->toBe($proved)
        ->and(app(AccountName::class)->show($second->token))->toBe(APW_NAME)
        ->and(app(AccountSessions::class)->check($first->token))->not->toBeNull()
        ->and(array_column(apwAudit(), 0))->toBe(['citizen_account.created', 'citizen_account.name_set'])
        ->and(apwRegister())->toBeNull();
});

it('stops making accounts once 500 numbers nobody proved were added today', function () {
    apwOwner(fn () => DB::insert(
        "INSERT INTO identity.citizen_accounts (kind, phone_lookup, phone_enc, preferred_locale, phone_verified_at)
         SELECT 'phone', 'hmac:synthetic-' || n, 'p2v1.synthetic', 'en', CASE WHEN n > 499 THEN clock_timestamp() END
         FROM generate_series(1, 510) n",
    ));

    expect(apwRegister())->toBeInstanceOf(AccountSession::class)
        ->and(fn () => apwRegister(null, APW_OTHER))->toThrow(AccountLimitReached::class);
});

it('lets the citizen role do nothing to accounts but through the functions', function () {
    apwRegister();
    $hash = hash('sha256', 'synthetic token');

    expect($this->isDenied(fn () => DB::select('SELECT 1 FROM identity.citizen_accounts')))->toBeTrue()
        ->and($this->isDenied(fn () => DB::update('UPDATE identity.citizen_accounts SET wrong_tries = 0')))->toBeTrue()
        ->and($this->isDenied(fn () => DB::select('SELECT * FROM identity.start_citizen_sign_in(?::uuid, ?)', [apwAccount()->id, $hash])))->toBeTrue()
        ->and($this->isDenied(fn () => DB::select('SELECT citizen.verify_phone_otp(?::uuid, ?)', [apwAccount()->id, 'hmac:synthetic'])))->toBeTrue();
});

it('refuses a call that is not a sign-in or an account, as invalid', function (string $sql, array $values) {
    expect(fn () => DB::transaction(fn () => DB::select($sql, $values)))->toThrow(QueryException::class, '22023');
})->with([
    'a sign-in by fax' => ['SELECT * FROM citizen.sign_in_password(?, ?, ?, ?)', ['fax', 'hmac:synthetic', 'hmac:synthetic-verifier', str_repeat('a', 64)]],
    'a sign-in by an email address' => ['SELECT * FROM citizen.sign_in_password(?, ?, ?, ?)', ['email', 'hmac:synthetic', 'hmac:synthetic-verifier', str_repeat('a', 64)]],
    'a sign-in with no token hash' => ['SELECT * FROM citizen.sign_in_password(?, ?, ?, ?)', ['phone', 'hmac:synthetic', 'hmac:synthetic-verifier', 'short']],
    'an account with no name' => [
        'SELECT * FROM citizen.register_account(?, ?, NULL, ?, ?, ?, NULL, NULL, NULL, NULL, ?)',
        ['hmac:synthetic', 'p2v1.synthetic', 'en', str_repeat('a', 32), str_repeat('v', 40), str_repeat('a', 64)],
    ],
    'an account with a short salt' => [
        'SELECT * FROM citizen.register_account(?, ?, ?, ?, ?, ?, NULL, NULL, NULL, NULL, ?)',
        ['hmac:synthetic', 'p2v1.synthetic', 'p2v1.synthetic', 'en', 'abc', str_repeat('v', 40), str_repeat('a', 64)],
    ],
    'an account with a short verifier' => [
        'SELECT * FROM citizen.register_account(?, ?, ?, ?, ?, ?, NULL, NULL, NULL, NULL, ?)',
        ['hmac:synthetic', 'p2v1.synthetic', 'p2v1.synthetic', 'en', str_repeat('a', 32), 'short', str_repeat('a', 64)],
    ],
]);

it('finds a number the same way the phone code does, and an address without regard to case', function () {
    $keys = app(AccountKeys::class);

    expect($keys->phone('0911 000 701'))->toBe(app(PhoneSignIn::class)->phoneLookup(APW_PHONE))
        ->and($keys->email(' Filer.One@Example.INVALID '))->toBe($keys->email('filer.one@example.invalid'))
        ->and($keys->email(APW_EMAIL))->not->toBe($keys->phone(APW_PHONE))
        ->and(fn () => $keys->email('not an address'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $keys->phone('+12025550123'))->toThrow(InvalidArgumentException::class);
});

it('derives one verifier per password and salt, keyed, and a stand-in salt that stays the same', function () {
    $passwords = app(PasswordVerifier::class);
    $salt = $passwords->newSalt();
    $verifier = $passwords->derive(APW_WORDS, $salt);

    expect($salt)->toMatch('/^[0-9a-f]{32}$/')
        ->and($passwords->newSalt())->not->toBe($salt)
        ->and($passwords->derive(APW_WORDS, $salt))->toBe($verifier)
        ->and($passwords->derive(APW_WORDS, $passwords->newSalt()))->not->toBe($verifier)
        ->and($passwords->derive(APW_WORDS.' ', $salt))->not->toBe($verifier)
        ->and(strlen($verifier))->toBeGreaterThanOrEqual(32)
        ->and($verifier)->not->toContain(APW_WORDS)
        ->and($passwords->standInSalt('hmac:one'))->toMatch('/^[0-9a-f]{32}$/')->toBe($passwords->standInSalt('hmac:one'))
        ->and($passwords->standInSalt('hmac:two'))->not->toBe($passwords->standInSalt('hmac:one'))
        ->and(fn () => $passwords->derive(APW_WORDS, 'not a salt'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $passwords->derive('', $salt))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $passwords->derive(str_repeat('a', 513), $salt))->toThrow(InvalidArgumentException::class);
});
