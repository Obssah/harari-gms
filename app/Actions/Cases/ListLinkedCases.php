<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The related cases of a case (screen C05; issue #220; Q78): its open
 * links, oldest first, each with the other case's reference and state.
 * The kind is link, split_from (this case was split off the other) or
 * split_into (the other was split off this case) (issue #323; Q122).
 * It runs in the staff RLS context, so a case the person cannot see is
 * not found, and a link to a case hidden from them is not listed.
 */
final class ListLinkedCases
{
    /**
     * @return list<array{id: string, kind: string, case_id: string, reference: string, state: string, reason: ?string, created_by: string, created_by_name: string, created_at: string}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT EXISTS (SELECT 1 FROM cases.cases WHERE id = ?::uuid)', [$caseId]) !== true) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{id: string, kind: string, case_id: string, reference: string, state: string, reason: ?string, created_by: string, created_by_name: string, created_at: string}> $rows */
            $rows = DB::select(
                "SELECT l.id,
                        CASE WHEN l.kind = 'link' THEN 'link' WHEN l.case_id = ?::uuid THEN 'split_from' ELSE 'split_into' END AS kind,
                        o.id AS case_id, o.reference, o.state, l.reason, l.created_by, s.name AS created_by_name, l.created_at
                 FROM cases.case_links l
                 JOIN cases.cases o ON o.id = CASE WHEN l.case_id = ?::uuid THEN l.linked_case_id ELSE l.case_id END
                 JOIN access.staff_users s ON s.id = l.created_by
                 WHERE (l.case_id = ?::uuid OR l.linked_case_id = ?::uuid) AND l.removed_at IS NULL
                 ORDER BY l.created_at, l.id",
                [$caseId, $caseId, $caseId, $caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'kind' => $row->kind,
                'case_id' => $row->case_id,
                'reference' => $row->reference,
                'state' => $row->state,
                'reason' => $row->reason,
                'created_by' => $row->created_by,
                'created_by_name' => $row->created_by_name,
                'created_at' => $row->created_at,
            ], $rows);
        });
    }
}
