<?php

namespace App\Actions\Messaging;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The public thread of a case on the staff side (screen C05b; issue #486;
 * Q168). Staff read it through RLS, oldest first, with the member of staff
 * who wrote each staff message (the citizen sees the role only). A case
 * officer, a supervisor or the queue handler posts to the citizen and
 * marks the citizen's messages read; the rules are in
 * messaging.post_message and messaging.mark_read.
 */
final class CaseThread
{
    /**
     * @return list<array{id: string, author_kind: string, author_name: ?string, author_role: ?string, body: ?string, language: ?string, created_at: string, read_at: ?string}>
     *
     * @throws CaseNotFound
     */
    public function forCase(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT EXISTS (SELECT 1 FROM cases.cases WHERE id = ?::uuid)', [$caseId]) !== true) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{id: string, author_kind: string, author_name: ?string, author_role: ?string, body: ?string, language: ?string, created_at: string, read_at: ?string}> $rows */
            $rows = DB::select(
                'SELECT m.id, m.author_kind, s.name AS author_name, m.author_role, m.body, m.language, m.created_at, m.read_at
                 FROM messaging.messages m LEFT JOIN access.staff_users s ON s.id = m.author_staff_id
                 WHERE m.case_id = ?::uuid
                 ORDER BY m.created_at, m.id',
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'author_kind' => $row->author_kind,
                'author_name' => $row->author_name,
                'author_role' => $row->author_role,
                'body' => $row->body,
                'language' => $row->language,
                'created_at' => $row->created_at,
                'read_at' => $row->read_at,
            ], $rows);
        });
    }

    /**
     * @return string the message's id
     *
     * @throws CaseNotFound|TransitionRefused|InvalidArgumentException
     */
    public function post(StaffUser $user, string $caseId, string $body, string $language, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT messaging.post_message(?::uuid, ?, ?, ?::inet)',
                [$caseId, $body, $language, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'post_message', $caseId);
        }
    }

    /**
     * @return int how many of the citizen's messages were newly marked read
     *
     * @throws CaseNotFound|TransitionRefused
     */
    public function markRead(StaffUser $user, string $caseId): int
    {
        try {
            return StaffContext::run($user->id, fn (): int => (int) DB::scalar(
                'SELECT messaging.mark_read(?::uuid)',
                [$caseId],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'mark_read', $caseId);
        }
    }
}
