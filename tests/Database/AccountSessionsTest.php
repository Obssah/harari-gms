<?php

use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\PhoneSignIn;
use App\Domain\Identity\AccountSession;
use App\Ports\KeyManager;
use App\Support\Crypto\VaultCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Citizen account sessions, part c (issue #374; threat model §5.3 pathway 4,
| TM-3.3; ASVS V7; Q147). The citizen site acts as gms_citizen; the owner
| only sets up and reads what a test checks. Synthetic numbers only.
*/

const ACS_PHONE = '+251911000301';
const ACS_OTHER = '+251711000302';

function acsSessions(): AccountSessions
{
    return app(AccountSessions::class);
}

/** Runs $callback as gms_citizen, keeping what it did in the test's transaction. */
function acsAsCitizen(Closure $callback): mixed
{
    DB::statement('SET LOCAL ROLE gms_citizen');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** The code of $challenge, opened as the sender would open it. */
function acsCode(string $challenge): string
{
    $row = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);

    return app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];
}

/** A wrong code for $challenge. */
function acsWrong(string $challenge): string
{
    return sprintf('%06d', ((int) acsCode($challenge) + 1) % 1_000_000);
}

/** A new code for $phone. Earlier codes and sign-ins move an hour back, so the hourly limit allows it. */
function acsChallenge(string $phone): string
{
    DB::statement('ALTER TABLE identity.otp_challenges DISABLE TRIGGER guard_otp_challenge');
    DB::update("UPDATE identity.otp_challenges SET requested_at = requested_at - interval '61 minutes'");
    DB::statement('ALTER TABLE identity.otp_challenges ENABLE TRIGGER guard_otp_challenge');
    DB::update("UPDATE identity.citizen_accounts SET last_sign_in_at = last_sign_in_at - interval '61 minutes'");

    return acsAsCitizen(fn () => app(PhoneSignIn::class)->start($phone, 'en'));
}

/** Signs $phone in with a right code: a new session. */
function acsSignIn(string $phone): AccountSession
{
    $challenge = acsChallenge($phone);
    $code = acsCode($challenge);
    $session = acsAsCitizen(fn () => app(PhoneSignIn::class)->verify($challenge, $code));
    expect($session)->toBeInstanceOf(AccountSession::class);

    return $session;
}

/** Moves a session's start (and so its expiry) and its last use back, past its guard, as the owner. */
function acsAge(string $sessionId, string $started, string $used): void
{
    DB::statement('ALTER TABLE identity.citizen_sessions DISABLE TRIGGER guard_citizen_session');
    DB::update(
        'UPDATE identity.citizen_sessions
         SET created_at = created_at - ?::interval, expires_at = expires_at - ?::interval, last_used_at = last_used_at - ?::interval
         WHERE id = ?',
        [$started, $started, $used, $sessionId],
    );
    DB::statement('ALTER TABLE identity.citizen_sessions ENABLE TRIGGER guard_citizen_session');
}

function acsRow(string $sessionId): object
{
    return DB::selectOne('SELECT * FROM identity.citizen_sessions WHERE id = ?', [$sessionId]);
}

it('starts a session with a right code, keeping only the token hash', function () {
    $session = acsSignIn(ACS_PHONE);
    $signedIn = acsAsCitizen(fn () => acsSessions()->check($session->token));
    $row = acsRow($session->sessionId);

    expect($session->token)->toMatch('/^[0-9a-f]{64}$/')
        ->and($session->failedTries)->toBe(0)
        ->and($signedIn?->accountId)->toBe($session->accountId)
        ->and($signedIn?->sessionId)->toBe($session->sessionId)
        ->and($signedIn?->expiresAt->format(DATE_RFC3339))->toBe($session->expiresAt->format(DATE_RFC3339))
        ->and($row->token_hash)->toBe(hash('sha256', $session->token))
        ->and($row->account_id)->toBe($session->accountId)
        ->and(DB::scalar("SELECT expires_at - created_at = interval '30 days' FROM identity.citizen_sessions WHERE id = ?", [$session->sessionId]))->toBeTrue()
        ->and(str_contains((string) json_encode([DB::select('SELECT * FROM identity.citizen_sessions'), DB::select('SELECT * FROM audit.events')]), $session->token))
        ->toBeFalse()
        ->and(DB::scalar(
            "SELECT count(*) FROM audit.events WHERE action = 'citizen_session.started' AND subject = ? AND data->>'account' = ?",
            ['identity.citizen_sessions:'.$session->sessionId, $session->accountId],
        ))->toBe(1);
});

it('starts no session for a wrong code', function () {
    $challenge = acsChallenge(ACS_PHONE);
    $wrong = acsWrong($challenge);

    expect(acsAsCitizen(fn () => app(PhoneSignIn::class)->verify($challenge, $wrong)))->toBeNull()
        ->and(DB::scalar('SELECT count(*) FROM identity.citizen_sessions'))->toBe(0)
        ->and(DB::scalar('SELECT wrong_tries FROM identity.otp_challenges WHERE id = ?', [$challenge]))->toBe(1);
});

it('tells the citizen of wrong codes on the number since the last sign-in', function () {
    $first = acsSignIn(ACS_PHONE);

    $tried = acsChallenge(ACS_PHONE);
    foreach ([1, 2] as $n) {
        $wrong = acsWrong($tried);
        acsAsCitizen(fn () => app(PhoneSignIn::class)->verify($tried, $wrong));
    }
    $elsewhere = acsChallenge(ACS_OTHER);
    $wrong = acsWrong($elsewhere);
    acsAsCitizen(fn () => app(PhoneSignIn::class)->verify($elsewhere, $wrong));

    $second = acsSignIn(ACS_PHONE);
    $third = acsSignIn(ACS_PHONE);
    // A new account counts the wrong codes on its number before it.
    $other = acsSignIn(ACS_OTHER);

    expect($first->failedTries)->toBe(0)
        ->and($second->failedTries)->toBe(2)
        ->and($second->accountId)->toBe($first->accountId)
        ->and($third->failedTries)->toBe(0)
        ->and($other->failedTries)->toBe(1)
        ->and($other->accountId)->not->toBe($first->accountId);
});

it('refuses a session hash that is not one, before the code counts', function () {
    $challenge = acsChallenge(ACS_PHONE);
    $hash = app(KeyManager::class)->hmac('blind-index', 'otp:'.$challenge.':'.acsWrong($challenge));

    acsAsCitizen(function () use ($challenge, $hash) {
        foreach (['', str_repeat('A', 64), str_repeat('0', 63)] as $bad) {
            DB::beginTransaction();
            expect(fn () => DB::select('SELECT * FROM citizen.sign_in_phone_otp(?::uuid, ?, ?)', [$challenge, $hash, $bad]))
                ->toThrow(QueryException::class, 'SHA-256');
            DB::rollBack();
        }
    });

    expect(DB::scalar('SELECT wrong_tries FROM identity.otp_challenges WHERE id = ?', [$challenge]))->toBe(0);
});

it('knows no token that is not live', function () {
    $live = acsSignIn(ACS_PHONE);
    $expired = acsSignIn(ACS_PHONE);
    $idle = acsSignIn(ACS_PHONE);
    $nearlyIdle = acsSignIn(ACS_PHONE);
    acsAge($expired->sessionId, '30 days 1 second', '1 hour');
    acsAge($idle->sessionId, '8 days', '7 days 1 second');
    acsAge($nearlyIdle->sessionId, '8 days', '6 days 23 hours');

    acsAsCitizen(function () use ($live, $expired, $idle, $nearlyIdle) {
        expect(acsSessions()->check($live->token))->not->toBeNull()
            ->and(acsSessions()->check($expired->token))->toBeNull()
            ->and(acsSessions()->check($idle->token))->toBeNull()
            ->and(acsSessions()->check($nearlyIdle->token))->not->toBeNull()
            ->and(acsSessions()->check(str_repeat('0', 64)))->toBeNull()
            ->and(acsSessions()->check(strtoupper($live->token)))->toBeNull()
            ->and(acsSessions()->check($live->token.'0'))->toBeNull()
            ->and(acsSessions()->check(null))->toBeNull();
    });
});

it('notes a use at most once a minute', function () {
    $session = acsSignIn(ACS_PHONE);
    acsAge($session->sessionId, '1 hour', '50 seconds');
    $before = acsRow($session->sessionId)->last_used_at;
    acsAsCitizen(fn () => acsSessions()->check($session->token));
    expect(acsRow($session->sessionId)->last_used_at)->toBe($before);

    acsAge($session->sessionId, '0 seconds', '11 seconds');
    $older = acsRow($session->sessionId)->last_used_at;
    acsAsCitizen(fn () => acsSessions()->check($session->token));
    expect(acsRow($session->sessionId)->last_used_at > $older)->toBeTrue()
        ->and(DB::scalar("SELECT last_used_at > clock_timestamp() - interval '5 seconds' FROM identity.citizen_sessions WHERE id = ?", [$session->sessionId]))->toBeTrue();
});

it('signs out once', function () {
    $session = acsSignIn(ACS_PHONE);
    $other = acsSignIn(ACS_PHONE);

    acsAsCitizen(function () use ($session, $other) {
        expect(acsSessions()->signOut($session->token))->toBeTrue()
            ->and(acsSessions()->check($session->token))->toBeNull()
            ->and(acsSessions()->signOut($session->token))->toBeFalse()
            ->and(acsSessions()->signOut('nonsense'))->toBeFalse()
            ->and(acsSessions()->check($other->token))->not->toBeNull();
    });

    expect(acsRow($session->sessionId)->ended_why)->toBe('signed_out')
        ->and(DB::scalar(
            "SELECT count(*) FROM audit.events WHERE action = 'citizen_session.ended' AND subject = ? AND data->>'why' = 'signed_out'",
            ['identity.citizen_sessions:'.$session->sessionId],
        ))->toBe(1);
});

it('lists and ends the account\'s own sessions only', function () {
    $mine = acsSignIn(ACS_PHONE);
    $phone = acsSignIn(ACS_PHONE);
    $theirs = acsSignIn(ACS_OTHER);
    acsAge($phone->sessionId, '1 day', '1 hour');

    acsAsCitizen(function () use ($mine, $phone, $theirs) {
        $list = acsSessions()->list($mine->token);
        expect(array_map(fn ($row) => [$row->sessionId, $row->current], $list))
            ->toBe([[$mine->sessionId, true], [$phone->sessionId, false]])
            ->and(acsSessions()->list('nonsense'))->toBe([])
            ->and(acsSessions()->end($mine->token, $theirs->sessionId))->toBeFalse()
            ->and(acsSessions()->end($mine->token, 'not-a-session'))->toBeFalse()
            ->and(acsSessions()->end('nonsense', $phone->sessionId))->toBeFalse()
            ->and(acsSessions()->end($mine->token, $phone->sessionId))->toBeTrue()
            ->and(acsSessions()->end($mine->token, $phone->sessionId))->toBeFalse()
            ->and(acsSessions()->check($phone->token))->toBeNull()
            ->and(acsSessions()->check($theirs->token))->not->toBeNull()
            ->and(array_map(fn ($row) => $row->sessionId, acsSessions()->list($mine->token)))->toBe([$mine->sessionId]);
    });

    expect(acsRow($phone->sessionId)->ended_why)->toBe('ended');
});

it('ends the least recently used session when a sixth starts', function () {
    $sessions = array_map(fn () => acsSignIn(ACS_PHONE), range(1, 5));
    $other = acsSignIn(ACS_OTHER);
    // The first was used last, so the second is the least recently used.
    DB::update('UPDATE identity.citizen_sessions SET last_used_at = clock_timestamp() WHERE id = ?', [$sessions[0]->sessionId]);
    $sixth = acsSignIn(ACS_PHONE);

    $live = acsAsCitizen(fn () => array_map(fn ($row) => $row->sessionId, acsSessions()->list($sixth->token)));
    expect($live)->toHaveCount(5)
        ->and($live)->not->toContain($sessions[1]->sessionId)
        ->and($live)->toContain($sessions[0]->sessionId)
        ->and(acsRow($sessions[1]->sessionId)->ended_why)->toBe('limit')
        ->and(acsRow($other->sessionId)->ended_at)->toBeNull()
        ->and(DB::scalar(
            "SELECT count(*) FROM audit.events WHERE action = 'citizen_session.ended' AND subject = ? AND data->>'why' = 'limit'",
            ['identity.citizen_sessions:'.$sessions[1]->sessionId],
        ))->toBe(1);
});

it('keeps what a session was made with, and an ended one as it ended', function () {
    $session = acsSignIn(ACS_PHONE);
    $other = acsSignIn(ACS_OTHER);

    foreach ([
        "UPDATE identity.citizen_sessions SET token_hash = repeat('a', 64) WHERE id = ?",
        "UPDATE identity.citizen_sessions SET account_id = '{$other->accountId}' WHERE id = ?",
        "UPDATE identity.citizen_sessions SET expires_at = expires_at - interval '1 day' WHERE id = ?",
        "UPDATE identity.citizen_sessions SET created_at = created_at - interval '1 day' WHERE id = ?",
        "UPDATE identity.citizen_sessions SET last_used_at = last_used_at - interval '1 second' WHERE id = ?",
        'DELETE FROM identity.citizen_sessions WHERE id = ?',
    ] as $sql) {
        DB::beginTransaction();
        expect(fn () => DB::statement($sql, [$session->sessionId]))->toThrow(QueryException::class, 'session');
        DB::rollBack();
    }

    acsAsCitizen(fn () => acsSessions()->signOut($session->token));
    foreach ([
        'UPDATE identity.citizen_sessions SET ended_at = NULL, ended_why = NULL WHERE id = ?',
        "UPDATE identity.citizen_sessions SET ended_why = 'ended' WHERE id = ?",
        'UPDATE identity.citizen_sessions SET last_used_at = clock_timestamp() WHERE id = ?',
    ] as $sql) {
        DB::beginTransaction();
        expect(fn () => DB::statement($sql, [$session->sessionId]))->toThrow(QueryException::class, 'stays ended');
        DB::rollBack();
    }
});

it('deletes sessions 30 days after they end, and no sooner', function () {
    $account = acsSignIn(ACS_PHONE)->accountId;
    $insert = fn (string $created, string $used, ?string $ended) => DB::scalar(
        "INSERT INTO identity.citizen_sessions (account_id, token_hash, created_at, last_used_at, expires_at, ended_at, ended_why)
         SELECT ?, encode(sha256(gen_random_uuid()::text::bytea), 'hex'), c, c + ?::interval, c + interval '30 days',
                CASE WHEN ?::interval IS NULL THEN NULL ELSE clock_timestamp() - ?::interval END,
                CASE WHEN ?::interval IS NULL THEN NULL ELSE 'signed_out' END
         FROM (SELECT clock_timestamp() - ?::interval AS c) t RETURNING id",
        [$account, $used, $ended, $ended, $ended, $created],
    );
    // Each pair turns on one end only: signed out, expired, or unused for 7 days.
    $gone = [
        $insert('40 days', '9 days', '30 days 1 minute'),
        $insert('60 days 1 minute', '25 days', null),
        $insert('40 days', '2 days', null),
    ];
    $kept = [
        $insert('40 days', '9 days', '29 days 23 hours'),
        $insert('59 days 23 hours', '25 days', null),
        $insert('40 days', '4 days', null),
    ];

    foreach ($kept as $id) {
        DB::beginTransaction();
        expect(fn () => DB::delete('DELETE FROM identity.citizen_sessions WHERE id = ?', [$id]))->toThrow(QueryException::class, '30 days');
        DB::rollBack();
    }
    expect(test()->asRole('gms_worker', null, fn () => DB::scalar('SELECT identity.tidy_citizen_sessions()')))->toBe(3)
        ->and(DB::scalar('SELECT count(*) FROM identity.citizen_sessions'))->toBe(7);
    $this->artisan('gms:account-sessions-tidy')
        ->expectsOutput('Deleted 3 sessions that ended over 30 days ago.')
        ->assertSuccessful();
    expect(DB::scalar('SELECT count(*) FROM identity.citizen_sessions'))->toBe(4)
        ->and(DB::scalar('SELECT count(*) FROM identity.citizen_sessions WHERE id = ANY(?::uuid[])', ['{'.implode(',', $kept).'}']))->toBe(3);
});

it('lets the citizen site call the session functions and nothing else', function () {
    expect($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM identity.citizen_sessions'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select("SELECT citizen.verify_phone_otp(gen_random_uuid(), 'x')"))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select("SELECT * FROM identity.live_citizen_session('x')"))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select("SELECT * FROM identity.start_citizen_session(gen_random_uuid(), repeat('a', 64))"))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT identity.tidy_citizen_sessions()'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', null, fn () => DB::select("SELECT * FROM citizen.account_session('x')"))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', null, fn () => DB::select("SELECT * FROM citizen.list_account_sessions('x')"))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', null, fn () => DB::select("SELECT citizen.end_account_session('x', NULL)"))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_worker', null, fn () => DB::select("SELECT * FROM citizen.sign_in_phone_otp(gen_random_uuid(), 'x', repeat('a', 64))"))))->toBeTrue()
        ->and($this->asRole('gms_citizen', null, fn () => DB::select("SELECT * FROM citizen.account_session(repeat('a', 64))")))->toBe([])
        ->and($this->asRole('gms_citizen', null, fn () => DB::select("SELECT * FROM citizen.list_account_sessions(repeat('a', 64))")))->toBe([])
        ->and($this->asRole('gms_citizen', null, fn () => DB::scalar("SELECT citizen.end_account_session(repeat('a', 64), NULL)")))->toBeFalse();
});
