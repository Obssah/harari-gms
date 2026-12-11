<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The Notes tab of the case workspace (screen C05; issue #190), oldest
 * first. It runs in the staff RLS context, so a case the person cannot
 * see, or is excluded from, is not found. A note of a tombstoned case
 * keeps its author and time, without its body.
 */
final class ListInternalNotes
{
    /**
     * @return list<array{id: string, author_staff_id: string, author_name: string, author_role: string, body: ?string, language: ?string, created_at: string}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT EXISTS (SELECT 1 FROM cases.cases WHERE id = ?::uuid)', [$caseId]) !== true) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{id: string, author_staff_id: string, author_name: string, author_role: string, body: ?string, language: ?string, created_at: string}> $rows */
            $rows = DB::select(
                'SELECT n.id, n.author_staff_id, s.name AS author_name, n.author_role, n.body, n.language, n.created_at
                 FROM cases.internal_notes n JOIN access.staff_users s ON s.id = n.author_staff_id
                 WHERE n.case_id = ?::uuid
                 ORDER BY n.created_at, n.id',
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'author_staff_id' => $row->author_staff_id,
                'author_name' => $row->author_name,
                'author_role' => $row->author_role,
                'body' => $row->body,
                'language' => $row->language,
                'created_at' => $row->created_at,
            ], $rows);
        });
    }
}
