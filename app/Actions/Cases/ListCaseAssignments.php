<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * A case's assignments, oldest first (issue #232; Q57; Q84): each office
 * it was given to, the officer who had it, and, for a handover, who
 * handed it over and why. It runs in the staff RLS context, so it lists
 * only a case the person can see.
 */
final class ListCaseAssignments
{
    /**
     * @return list<array{id: string, office_id: string, officer_id: ?string, officer_name: ?string, assigned_at: string, accepted_at: ?string, ended_at: ?string, handed_by: ?string, handed_by_name: ?string, handed_role: ?string, handover_reason: ?string}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?::uuid', [$caseId]) !== 1) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{id: string, office_id: string, officer_id: ?string, officer_name: ?string, assigned_at: string, accepted_at: ?string, ended_at: ?string, handed_by: ?string, handed_by_name: ?string, handed_role: ?string, handover_reason: ?string}> $rows */
            $rows = DB::select(
                'SELECT a.id, a.office_id, a.officer_id, o.name AS officer_name, a.assigned_at, a.accepted_at, a.ended_at,
                        h.handed_by, hb.name AS handed_by_name, h.handed_role, h.reason AS handover_reason
                 FROM cases.assignments a
                 LEFT JOIN access.staff_users o ON o.id = a.officer_id
                 LEFT JOIN cases.officer_handovers h ON h.to_assignment_id = a.id
                 LEFT JOIN access.staff_users hb ON hb.id = h.handed_by
                 WHERE a.case_id = ?::uuid
                 ORDER BY a.assigned_at, a.id',
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'office_id' => $row->office_id,
                'officer_id' => $row->officer_id,
                'officer_name' => $row->officer_name,
                'assigned_at' => $row->assigned_at,
                'accepted_at' => $row->accepted_at,
                'ended_at' => $row->ended_at,
                'handed_by' => $row->handed_by,
                'handed_by_name' => $row->handed_by_name,
                'handed_role' => $row->handed_role,
                'handover_reason' => $row->handover_reason,
            ], $rows);
        });
    }
}
