<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The open duplicate suspicions of a case, either way round, oldest
 * first (screens C05 and C06; issue #224; Q80). Each names the other
 * case, its reference and state, and whether this case is the suspected
 * duplicate or the original. It runs in the staff RLS context, so a case
 * the person cannot see is not found, and a suspicion naming a case
 * hidden from them is not listed.
 */
final class ListDuplicateSuspicions
{
    /**
     * @return list<array{id: string, this_case_is: string, case_id: string, reference: string, state: string, reason: ?string, marked_by: string, marked_by_name: string, marked_role: string, marked_at: string}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT EXISTS (SELECT 1 FROM cases.cases WHERE id = ?::uuid)', [$caseId]) !== true) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{id: string, this_case_is: string, case_id: string, reference: string, state: string, reason: ?string, marked_by: string, marked_by_name: string, marked_role: string, marked_at: string}> $rows */
            $rows = DB::select(
                "SELECT d.id, CASE WHEN d.case_id = ?::uuid THEN 'duplicate' ELSE 'original' END AS this_case_is,
                        o.id AS case_id, o.reference, o.state, d.reason, d.marked_by, s.name AS marked_by_name, d.marked_role, d.marked_at
                 FROM cases.duplicate_suspicions d
                 JOIN cases.cases o ON o.id = CASE WHEN d.case_id = ?::uuid THEN d.original_case_id ELSE d.case_id END
                 JOIN access.staff_users s ON s.id = d.marked_by
                 WHERE (d.case_id = ?::uuid OR d.original_case_id = ?::uuid) AND d.cleared_at IS NULL
                 ORDER BY d.marked_at, d.id",
                [$caseId, $caseId, $caseId, $caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'this_case_is' => $row->this_case_is,
                'case_id' => $row->case_id,
                'reference' => $row->reference,
                'state' => $row->state,
                'reason' => $row->reason,
                'marked_by' => $row->marked_by,
                'marked_by_name' => $row->marked_by_name,
                'marked_role' => $row->marked_role,
                'marked_at' => $row->marked_at,
            ], $rows);
        });
    }
}
