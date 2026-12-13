<?php

namespace App\Support\Auth;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Date;
use SessionHandlerInterface;

/**
 * Which sessions each staff member has open, so they can see them and end
 * the ones they do not recognise (ADR-0023; data-model.md §3.7: "See and
 * end my sessions" reads Valkey, not the database).
 *
 * Kept in the cache store (Valkey in production) next to the sessions. A
 * session is shown by an opaque handle, the SHA-256 of its id: the id
 * itself never reaches a page. Entries whose session has gone (signed out,
 * expired, ended) are dropped when the list is read. No IP address or
 * user agent is kept here.
 */
final class StaffSessionRegistry
{
    public function __construct(private readonly Repository $cache) {}

    public function add(string $staffId, string $sessionId): void
    {
        $now = self::now();
        $entries = $this->entries($staffId);
        $entries[self::handle($sessionId)] = ['id' => $sessionId, 'started_at' => $now, 'last_seen_at' => $now];
        $this->save($staffId, $entries);
    }

    /**
     * Follows a session to the new id it was given at a re-authentication
     * (StepUpCode; ASVS V7.2.4; issue #821), keeping when it started.
     */
    public function replace(string $staffId, string $oldSessionId, string $newSessionId): void
    {
        $entries = $this->entries($staffId);
        $old = $entries[self::handle($oldSessionId)] ?? null;
        unset($entries[self::handle($oldSessionId)]);
        $entries[self::handle($newSessionId)] = ['id' => $newSessionId, 'started_at' => $old['started_at'] ?? self::now(), 'last_seen_at' => self::now()];
        $this->save($staffId, $entries);
    }

    public function touch(string $staffId, string $sessionId): void
    {
        $entries = $this->entries($staffId);
        $handle = self::handle($sessionId);

        if (isset($entries[$handle])) {
            $entries[$handle]['last_seen_at'] = self::now();
            $this->save($staffId, $entries);
        }
    }

    public function remove(string $staffId, string $sessionId): void
    {
        $entries = $this->entries($staffId);
        unset($entries[self::handle($sessionId)]);
        $this->save($staffId, $entries);
    }

    /**
     * The person's open sessions, newest first.
     *
     * @return list<array{handle: string, started_at: int, last_seen_at: int, current: bool}>
     */
    public function list(string $staffId, string $currentSessionId, SessionHandlerInterface $handler): array
    {
        $entries = array_filter(
            $this->entries($staffId),
            fn (array $entry): bool => $entry['id'] === $currentSessionId || $handler->read($entry['id']) !== '',
        );
        $this->save($staffId, $entries);

        $current = self::handle($currentSessionId);
        $list = [];
        foreach ($entries as $handle => $entry) {
            $list[] = [
                'handle' => $handle,
                'started_at' => $entry['started_at'],
                'last_seen_at' => $entry['last_seen_at'],
                'current' => $handle === $current,
            ];
        }

        usort($list, fn (array $a, array $b): int => $b['started_at'] <=> $a['started_at']);

        return $list;
    }

    /**
     * Ends one of the person's own sessions, found by its handle. Returns
     * false for a handle that is not theirs.
     */
    public function end(string $staffId, string $handle, SessionHandlerInterface $handler): bool
    {
        $entries = $this->entries($staffId);

        if (! isset($entries[$handle])) {
            return false;
        }

        $handler->destroy($entries[$handle]['id']);
        unset($entries[$handle]);
        $this->save($staffId, $entries);

        return true;
    }

    /**
     * Ends every one of the person's sessions except $currentSessionId
     * (issue #753). Returns how many were still open.
     */
    public function endOthers(string $staffId, string $currentSessionId, SessionHandlerInterface $handler): int
    {
        $entries = $this->entries($staffId);
        $current = self::handle($currentSessionId);
        $ended = 0;

        foreach ($entries as $handle => $entry) {
            if ($handle === $current) {
                continue;
            }

            if ($handler->read($entry['id']) !== '') {
                $ended++;
            }
            $handler->destroy($entry['id']);
            unset($entries[$handle]);
        }

        $this->save($staffId, $entries);

        return $ended;
    }

    public static function handle(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    /**
     * @return array<string, array{id: string, started_at: int, last_seen_at: int}>
     */
    private function entries(string $staffId): array
    {
        $entries = $this->cache->get(self::key($staffId));

        return is_array($entries) ? $entries : [];
    }

    /**
     * @param  array<string, array{id: string, started_at: int, last_seen_at: int}>  $entries
     */
    private function save(string $staffId, array $entries): void
    {
        if ($entries === []) {
            $this->cache->forget(self::key($staffId));

            return;
        }

        // No entry can outlive the absolute session limit.
        $this->cache->put(self::key($staffId), $entries, StaffSession::ABSOLUTE_SECONDS + 60);
    }

    private static function key(string $staffId): string
    {
        return 'staff-sessions:'.$staffId;
    }

    private static function now(): int
    {
        return (int) Date::now()->format('U');
    }
}
