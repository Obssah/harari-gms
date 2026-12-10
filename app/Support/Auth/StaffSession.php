<?php

namespace App\Support\Auth;

use App\Models\StaffUser;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Date;

/**
 * Staff session limits (ADR-0023; threat model TM-4.4): 15 minutes idle,
 * 10 hours in all, and ended when sessions_valid_after moves past the
 * session's start (role change, lock, disable). Times are kept in the
 * session as microseconds since the epoch.
 */
final class StaffSession
{
    public const IDLE_SECONDS = 15 * 60;

    public const ABSOLUTE_SECONDS = 10 * 60 * 60;

    private const STARTED = 'staff_session.started_at';

    private const LAST_SEEN = 'staff_session.last_seen_at';

    public static function start(Session $session): void
    {
        $now = self::now();
        $session->put(self::STARTED, $now);
        $session->put(self::LAST_SEEN, $now);
    }

    public static function touch(Session $session): void
    {
        $session->put(self::LAST_SEEN, self::now());
    }

    /**
     * Why this session must end now, or null while it may go on.
     *
     * @return 'not_started'|'revoked'|'absolute'|'idle'|null
     */
    public static function endReason(Session $session, StaffUser $user): ?string
    {
        $started = $session->get(self::STARTED);
        $lastSeen = $session->get(self::LAST_SEEN);

        if (! is_int($started) || ! is_int($lastSeen)) {
            return 'not_started';
        }

        $now = self::now();

        return match (true) {
            $user->sessionsValidAfterMicros() > $started => 'revoked',
            $now - $started > self::ABSOLUTE_SECONDS * 1_000_000 => 'absolute',
            $now - $lastSeen > self::IDLE_SECONDS * 1_000_000 => 'idle',
            default => null,
        };
    }

    private static function now(): int
    {
        return (int) Date::now()->format('Uu');
    }
}
