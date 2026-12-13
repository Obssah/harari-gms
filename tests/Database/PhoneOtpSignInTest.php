<?php

use App\Actions\Citizen\PhoneSignIn;
use App\Domain\Identity\AccountSession;
use App\Domain\Identity\OtpCodeEnded;
use App\Domain\Identity\OtpLimitReached;
use App\Ports\KeyManager;
use App\Support\Crypto\FieldCipher;
use App\Support\Crypto\VaultCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Citizen accounts and phone OTP sign-in, part a (issue #370; notifications.md
| §9; threat model §5.3, TM-3.5; Q145). The citizen site acts as gms_citizen;
| the owner only reads what a test checks. Synthetic numbers only.
*/

const OTP_PHONE = '+251911000101';
const OTP_OTHER = '+251711000102';

function otpSignIn(): PhoneSignIn
{
    return app(PhoneSignIn::class);
}

/** Runs $callback as gms_citizen, in a savepoint rolled back at the end. */
function otpAsCitizen(Closure $callback): mixed
{
    return test()->asRole('gms_citizen', null, $callback);
}

/** The challenge row, read past RLS as the owner of the test's transaction. */
function otpRow(string $challenge): ?object
{
    DB::statement('SET LOCAL ROLE NONE');

    return DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);
}

/** The code, opened as the sender would open it. */
function otpCode(string $challenge): string
{
    $row = otpRow($challenge);
    DB::statement('SET LOCAL ROLE gms_citizen');

    return app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];
}

/** A wrong code for $challenge: the right one, plus one, mod 10^6. */
function otpWrong(string $challenge): string
{
    return sprintf('%06d', ((int) otpCode($challenge) + 1) % 1_000_000);
}

/** Inserts $count challenges for $lookup, $ago ago, as the owner. */
function otpPast(string $lookup, int $count, string $ago): void
{
    DB::statement('SET LOCAL ROLE NONE');
    DB::insert(
        "INSERT INTO identity.otp_challenges (id, phone_lookup, locale, code_hash, requested_at)
         SELECT gen_random_uuid(), ?, 'en', 'hmac:synthetic', clock_timestamp() - ?::interval FROM generate_series(1, ?)",
        [$lookup, $ago, $count],
    );
    DB::statement('SET LOCAL ROLE gms_citizen');
}

it('signs a citizen in with the right code, making the account once', function () {
    otpAsCitizen(function () {
        $first = otpSignIn()->start('0911 000 101', 'om');
        $account = otpSignIn()->verify($first, otpCode($first))?->accountId;

        $second = otpSignIn()->start(OTP_PHONE, 'en');
        $again = otpSignIn()->verify($second, otpCode($second))?->accountId;

        DB::statement('SET LOCAL ROLE NONE');
        $row = DB::selectOne('SELECT * FROM identity.citizen_accounts WHERE id = ?', [$account]);
        $used = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$first]);

        expect($account)->toBeString()
            ->and($again)->toBe($account)
            ->and(DB::scalar('SELECT count(*) FROM identity.citizen_accounts'))->toBe(1)
            ->and($row->kind)->toBe('phone')
            ->and($row->preferred_locale)->toBe('om')
            ->and($row->phone_lookup)->toBe(otpSignIn()->phoneLookup(OTP_PHONE))
            ->and(app(FieldCipher::class)->decrypt($row->phone_enc, 'identity.citizen_accounts.phone_enc'))->toBe(OTP_PHONE)
            ->and($used->account_id)->toBe($account)
            ->and($used->used_at)->not->toBeNull()
            ->and([$used->phone_p2, $used->wrapped_dek, $used->phone_enc, $used->code_enc])->toBe([null, null, null, null]);
    });
});

it('makes a fresh code each time, and keys the hashes as Q145 says', function () {
    otpAsCitizen(function () {
        $challenges = [otpSignIn()->start(OTP_PHONE, 'en'), otpSignIn()->start(OTP_PHONE, 'en'), otpSignIn()->start(OTP_PHONE, 'en')];
        $codes = array_map(otpCode(...), $challenges);
        $row = otpRow($challenges[0]);
        $keys = app(KeyManager::class);

        expect(array_unique($codes))->not->toHaveCount(1)
            ->and($row->code_hash)->toBe($keys->hmac('blind-index', "otp:{$challenges[0]}:{$codes[0]}"))
            ->and($row->phone_lookup)->toBe($keys->hmac('blind-index', 'phone:'.OTP_PHONE));
    });
});

it('keeps neither the number nor the code in clear, nor as a plain hash', function () {
    otpAsCitizen(function () {
        $challenge = otpSignIn()->start(OTP_PHONE, 'en');
        $code = otpCode($challenge);
        otpSignIn()->verify($challenge, $code);

        DB::statement('SET LOCAL ROLE NONE');
        $kept = json_encode([
            DB::select('SELECT * FROM identity.otp_challenges'),
            DB::select('SELECT * FROM identity.citizen_accounts'),
            DB::select("SELECT action, subject, data FROM audit.events WHERE action LIKE 'otp.%' OR action LIKE 'citizen_account.%'"),
        ]);

        expect($kept)->not->toContain('911000101')
            ->and($kept)->not->toContain($code)
            ->and($kept)->not->toContain(hash('sha256', OTP_PHONE))
            ->and($kept)->not->toContain(hash('sha256', $code))
            ->and(DB::select("SELECT action FROM audit.events WHERE action LIKE 'otp.%' OR action LIKE 'citizen_account.%' ORDER BY id"))
            ->sequence(
                fn ($e) => $e->action->toBe('otp.requested'),
                fn ($e) => $e->action->toBe('citizen_account.created'),
                fn ($e) => $e->action->toBe('otp.verified'),
            );
    });
});

it('counts a wrong code, and ends the code at the fifth', function () {
    otpAsCitizen(function () {
        $challenge = otpSignIn()->start(OTP_PHONE, 'en');
        $wrong = otpWrong($challenge);

        foreach (range(1, 4) as $try) {
            expect(otpSignIn()->verify($challenge, $wrong))->toBeNull()
                ->and(otpRow($challenge)->wrong_tries)->toBe($try);
            DB::statement('SET LOCAL ROLE gms_citizen');
        }
        $right = otpCode($challenge);
        expect(otpSignIn()->verify($challenge, $wrong))->toBeNull();

        $row = otpRow($challenge);
        DB::statement('SET LOCAL ROLE gms_citizen');

        expect($row->wrong_tries)->toBe(5)
            ->and($row->given_up_at)->not->toBeNull()
            ->and([$row->phone_p2, $row->wrapped_dek])->toBe([null, null])
            ->and(fn () => otpSignIn()->verify($challenge, $right))->toThrow(OtpCodeEnded::class);
    });
});

it('ends a sent code at the fifth wrong try too, and never lowers the tries', function () {
    otpAsCitizen(function () {
        $challenge = otpSignIn()->start(OTP_PHONE, 'en');
        $right = otpCode($challenge);
        $wrong = otpWrong($challenge);
        DB::statement('SET LOCAL ROLE NONE');
        DB::update('UPDATE identity.otp_challenges SET sent_at = clock_timestamp(), wrapped_dek = NULL, phone_enc = NULL, code_enc = NULL WHERE id = ?', [$challenge]);
        DB::statement('SET LOCAL ROLE gms_citizen');

        expect(otpSignIn()->verify($challenge, $wrong))->toBeNull();
        DB::statement('SET LOCAL ROLE NONE');
        DB::beginTransaction();
        expect(fn () => DB::update('UPDATE identity.otp_challenges SET wrong_tries = 0 WHERE id = ?', [$challenge]))->toThrow(QueryException::class, 'a code');
        DB::rollBack();
        DB::statement('SET LOCAL ROLE gms_citizen');

        foreach (range(2, 5) as $try) {
            otpSignIn()->verify($challenge, $wrong);
        }
        $row = otpRow($challenge);
        DB::statement('SET LOCAL ROLE gms_citizen');

        expect($row->given_up_at)->toBeNull()
            ->and($row->phone_p2)->toBeNull()
            ->and(fn () => otpSignIn()->verify($challenge, $right))->toThrow(OtpCodeEnded::class);
    });
});

it('binds the code to its challenge, and uses it once', function () {
    otpAsCitizen(function () {
        $first = otpSignIn()->start(OTP_PHONE, 'en');
        $second = otpSignIn()->start(OTP_PHONE, 'en');
        $code = otpCode($first);

        if ($code !== otpCode($second)) {
            expect(otpSignIn()->verify($second, $code))->toBeNull();
        }
        expect(otpSignIn()->verify($first, $code))->toBeInstanceOf(AccountSession::class)
            ->and(fn () => otpSignIn()->verify($first, $code))->toThrow(OtpCodeEnded::class);
    });
});

it('ends a code after 5 minutes, and knows no other challenge', function () {
    otpAsCitizen(function () {
        $challenge = otpSignIn()->start(OTP_PHONE, 'en');
        $code = otpCode($challenge);
        DB::statement('SET LOCAL ROLE NONE');
        DB::statement('ALTER TABLE identity.otp_challenges DISABLE TRIGGER guard_otp_challenge');
        DB::update("UPDATE identity.otp_challenges SET requested_at = requested_at - interval '5 minutes 1 second' WHERE id = ?", [$challenge]);
        DB::statement('ALTER TABLE identity.otp_challenges ENABLE TRIGGER guard_otp_challenge');
        DB::statement('SET LOCAL ROLE gms_citizen');

        expect(fn () => otpSignIn()->verify($challenge, $code))->toThrow(OtpCodeEnded::class)
            ->and(fn () => otpSignIn()->verify('01939a5e-0000-7000-8000-000000000000', '123456'))->toThrow(OtpCodeEnded::class);
    });
});

it('sends 3 codes an hour and 10 a day to one number', function () {
    otpAsCitizen(function () {
        foreach (range(1, 3) as $n) {
            otpSignIn()->start(OTP_PHONE, 'en');
        }
        expect(fn () => otpSignIn()->start(OTP_PHONE, 'en'))->toThrow(OtpLimitReached::class)
            ->and(otpSignIn()->start(OTP_OTHER, 'en'))->toBeString();

        $lookup = otpSignIn()->phoneLookup(OTP_OTHER);
        otpPast($lookup, 2, '61 minutes');
        expect(otpSignIn()->start(OTP_OTHER, 'en'))->toBeString();
        otpPast($lookup, 6, '23 hours');
        expect(fn () => otpSignIn()->start(OTP_OTHER, 'en'))->toThrow(OtpLimitReached::class);
    });
});

it('counts the day by 24 hours for one number', function () {
    otpAsCitizen(function () {
        $lookup = otpSignIn()->phoneLookup(OTP_PHONE);
        otpPast($lookup, 9, '2 hours');
        otpPast($lookup, 5, '24 hours 1 minute');
        expect(otpSignIn()->start(OTP_PHONE, 'en'))->toBeString()
            ->and(fn () => otpSignIn()->start(OTP_PHONE, 'en'))->toThrow(OtpLimitReached::class);
    });
});

it('stops at the daily budget across all numbers', function () {
    otpAsCitizen(function () {
        DB::statement('SET LOCAL ROLE NONE');
        DB::insert(
            "INSERT INTO identity.otp_challenges (id, phone_lookup, locale, code_hash, requested_at)
             SELECT gen_random_uuid(), 'hmac:other-' || n, 'en', 'hmac:synthetic',
                    greatest(clock_timestamp() - interval '1 minute', date_trunc('day', clock_timestamp() AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')
             FROM generate_series(1, 1999) AS n",
        );
        // Yesterday's codes (Addis Ababa day) do not count.
        DB::insert(
            "INSERT INTO identity.otp_challenges (id, phone_lookup, locale, code_hash, requested_at)
             SELECT gen_random_uuid(), 'hmac:yesterday-' || n, 'en', 'hmac:synthetic',
                    (date_trunc('day', clock_timestamp() AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa') - interval '1 minute'
             FROM generate_series(1, 5) AS n",
        );
        DB::statement('SET LOCAL ROLE gms_citizen');

        expect(otpSignIn()->start(OTP_PHONE, 'en'))->toBeString()
            ->and(fn () => otpSignIn()->start(OTP_OTHER, 'en'))->toThrow(OtpLimitReached::class);
    });
});

it('spends at most 100 codes an hour on one block of numbers (threat model TM-3.5; Q191)', function () {
    otpAsCitizen(function () {
        DB::statement('SET LOCAL ROLE NONE');
        $past = fn (string $prefix, int $count, string $ago) => DB::insert(
            "INSERT INTO identity.otp_challenges (id, phone_lookup, phone_prefix, locale, code_hash, requested_at)
             SELECT gen_random_uuid(), 'hmac:block-' || ? || '-' || n, ?, 'en', 'hmac:synthetic', clock_timestamp() - ?::interval
             FROM generate_series(1, ?) AS n",
            [$prefix.$ago, $prefix, $ago, $count],
        );
        $past('+251911', 98, '59 minutes');
        $past('+251911', 50, '61 minutes');
        $past('+251712', 300, '10 minutes');
        DB::statement('SET LOCAL ROLE gms_citizen');

        $first = otpSignIn()->start(OTP_PHONE, 'en');
        expect(otpRow($first)->phone_prefix)->toBe('+251911');
        DB::statement('SET LOCAL ROLE gms_citizen');

        expect(otpSignIn()->start('0911 000 103', 'en'))->toBeString()
            ->and(fn () => otpSignIn()->start('+251 911 000 104', 'en'))->toThrow(OtpLimitReached::class)
            // Another block, and a number of the next block up, are not held up.
            ->and(otpSignIn()->start('+251913000105', 'en'))->toBeString()
            ->and(PhoneSignIn::prefix('0911000101'))->toBe('+251911');
    });
});

it('refuses a code without its block, or with a block that is not one', function () {
    $call = fn (?string $prefix) => otpAsCitizen(fn () => DB::select(
        "SELECT citizen.start_phone_otp(gen_random_uuid(), 'hmac:no-block', ?, 'en', 'hmac:synthetic', NULL, NULL, NULL, NULL)",
        [$prefix],
    ));

    expect(fn () => $call(null))->toThrow(QueryException::class, 'a code needs the block of its number')
        ->and(fn () => $call('+25191'))->toThrow(QueryException::class, 'otp_challenges_phone_prefix_check')
        ->and(fn () => $call('+251511'))->toThrow(QueryException::class, 'otp_challenges_phone_prefix_check')
        ->and($call('+251711'))->toHaveCount(1);
});

it('refuses what is not a number, a language or a code', function () {
    expect(fn () => otpSignIn()->start('+12025550123', 'en'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => otpSignIn()->start('0811 000 101', 'en'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => otpSignIn()->start(OTP_PHONE, 'so'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => otpSignIn()->verify('01939a5e-0000-7000-8000-000000000000', '12345'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => otpSignIn()->verify('not-a-challenge', '123456'))->toThrow(InvalidArgumentException::class);
});

it('lets the citizen site call the functions and read no table', function () {
    expect($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM identity.otp_challenges'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM identity.citizen_accounts'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', null, fn () => otpSignIn()->start(OTP_PHONE, 'en'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_worker', null, fn () => DB::select("SELECT citizen.verify_phone_otp(gen_random_uuid(), 'x')"))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT identity.tidy_otp_challenges()'))))->toBeTrue()
        ->and($this->asRole('gms_worker', null, fn () => DB::scalar('SELECT identity.tidy_otp_challenges()')))->toBe(0);
});

it('wipes what a spent code no longer needs, and deletes codes after 2 days', function () {
    $live = otpAsCitizenKeep(fn () => otpSignIn()->start(OTP_PHONE, 'en'));
    $spent = otpAsCitizenKeep(fn () => otpSignIn()->start(OTP_OTHER, 'en'));
    otpPast(otpSignIn()->phoneLookup(OTP_OTHER), 1, '2 days 1 minute');
    DB::statement('RESET ROLE');
    DB::statement('ALTER TABLE identity.otp_challenges DISABLE TRIGGER guard_otp_challenge');
    DB::update("UPDATE identity.otp_challenges SET requested_at = requested_at - interval '6 minutes' WHERE id = ?", [$spent]);
    DB::statement('ALTER TABLE identity.otp_challenges ENABLE TRIGGER guard_otp_challenge');

    expect(DB::scalar('SELECT identity.tidy_otp_challenges()'))->toBe(1)
        ->and(DB::scalar('SELECT count(*) FROM identity.otp_challenges'))->toBe(2);
    $wiped = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$spent]);
    $kept = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$live]);

    expect([$wiped->phone_p2, $wiped->wrapped_dek, $wiped->phone_enc, $wiped->code_enc])->toBe([null, null, null, null])
        ->and($wiped->given_up_at)->not->toBeNull()
        ->and($kept->phone_p2)->not->toBeNull()
        ->and($kept->wrapped_dek)->not->toBeNull()
        ->and($kept->given_up_at)->toBeNull();
});

it('keeps what was asked and refuses early deletes', function () {
    $challenge = otpAsCitizenKeep(fn () => otpSignIn()->start(OTP_PHONE, 'en'));
    $code = otpAsCitizenKeep(fn () => otpCode($challenge));
    DB::statement('RESET ROLE');

    foreach ([
        "UPDATE identity.otp_challenges SET code_hash = 'hmac:other' WHERE id = ?",
        "UPDATE identity.otp_challenges SET phone_lookup = 'hmac:other' WHERE id = ?",
        "UPDATE identity.otp_challenges SET locale = 'am' WHERE id = ?",
        "UPDATE identity.otp_challenges SET phone_p2 = 'p2v1.other' WHERE id = ?",
        "UPDATE identity.otp_challenges SET code_enc = 'v1.other' WHERE id = ?",
        'DELETE FROM identity.otp_challenges WHERE id = ?',
    ] as $sql) {
        DB::beginTransaction();
        expect(fn () => DB::statement($sql, [$challenge]))->toThrow(QueryException::class, 'a code');
        DB::rollBack();
    }

    $account = otpAsCitizenKeep(fn () => otpSignIn()->verify($challenge, $code)?->accountId);
    DB::statement('RESET ROLE');
    DB::insert("INSERT INTO identity.citizen_accounts (kind, phone_lookup, phone_enc, preferred_locale) VALUES ('phone', 'hmac:lonely', 'p2v1.synthetic', 'en')");
    foreach ([
        "UPDATE identity.otp_challenges SET wrong_tries = 1 WHERE id = '{$challenge}'",
        "UPDATE identity.citizen_accounts SET phone_lookup = 'hmac:other' WHERE id = '{$account}'",
        "UPDATE identity.citizen_accounts SET created_at = created_at - interval '1 day' WHERE id = '{$account}'",
        "DELETE FROM identity.citizen_accounts WHERE id = '{$account}'",
        "DELETE FROM identity.citizen_accounts WHERE phone_lookup = 'hmac:lonely'",
    ] as $sql) {
        DB::beginTransaction();
        expect(fn () => DB::statement($sql))->toThrow(QueryException::class);
        DB::rollBack();
    }
});

/** Runs $callback as gms_citizen and keeps what it did, for the rest of the test. */
function otpAsCitizenKeep(Closure $callback): mixed
{
    DB::statement('SET LOCAL ROLE gms_citizen');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}
