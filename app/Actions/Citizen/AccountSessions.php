<?php

namespace App\Actions\Citizen;

use App\Domain\Identity\AccountSessionRow;
use App\Domain\Identity\SignedIn;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Citizen account sessions (issue #374; threat model §5.3 pathway 4; Q147).
 * A token is 64 hex characters (256 random bits); the database gets only
 * its SHA-256. Anything else is no session, and is not looked up.
 *
 * A session ends after 7 days unused or 30 days in all, when the citizen
 * signs out or ends it from another session, or when a sixth one starts.
 */
final class AccountSessions
{
    /** A new token. */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** What the database keeps of a token, or null for what is not one. */
    public static function hash(#[\SensitiveParameter] ?string $token): ?string
    {
        return $token !== null && preg_match('/^[0-9a-f]{64}$/', $token) === 1 ? hash('sha256', $token) : null;
    }

    /** The signed-in account, or null for no live session. */
    public function check(#[\SensitiveParameter] ?string $token): ?SignedIn
    {
        $hash = self::hash($token);
        if ($hash === null) {
            return null;
        }

        /** @var list<object{account_id: string, session_id: string, expires_at: string}> $rows */
        $rows = DB::transaction(fn () => DB::select('SELECT * FROM citizen.account_session(?)', [$hash]));

        return $rows === [] ? null : new SignedIn(
            $rows[0]->account_id,
            $rows[0]->session_id,
            new DateTimeImmutable($rows[0]->expires_at),
        );
    }

    /** Ends this session. False when it was not live. */
    public function signOut(#[\SensitiveParameter] ?string $token): bool
    {
        return $this->endSession($token, null);
    }

    /** Ends another session of the same account. False when there was none to end. */
    public function end(#[\SensitiveParameter] ?string $token, string $sessionId): bool
    {
        return Str::isUuid($sessionId) && $this->endSession($token, $sessionId);
    }

    /** @return list<AccountSessionRow> the account's live sessions, most recently used first */
    public function list(#[\SensitiveParameter] ?string $token): array
    {
        $hash = self::hash($token);
        if ($hash === null) {
            return [];
        }

        /** @var list<object{session_id: string, created_at: string, last_used_at: string, expires_at: string, current: bool}> $rows */
        $rows = DB::transaction(fn () => DB::select('SELECT * FROM citizen.list_account_sessions(?)', [$hash]));

        return array_map(fn (object $row): AccountSessionRow => new AccountSessionRow(
            $row->session_id,
            new DateTimeImmutable($row->created_at),
            new DateTimeImmutable($row->last_used_at),
            new DateTimeImmutable($row->expires_at),
            $row->current,
        ), $rows);
    }

    private function endSession(#[\SensitiveParameter] ?string $token, ?string $sessionId): bool
    {
        $hash = self::hash($token);
        if ($hash === null) {
            return false;
        }

        return (bool) DB::transaction(fn (): mixed => DB::scalar(
            'SELECT citizen.end_account_session(?, ?::uuid)',
            [$hash, $sessionId],
        ));
    }
}
