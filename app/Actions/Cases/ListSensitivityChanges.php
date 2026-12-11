<?php

namespace App\Actions\Cases;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * A case's sensitivity changes, oldest first, for the case history on C05
 * (issue #222; Q79). It runs in the staff RLS context, so a person reads
 * only the changes of a case they can see now; the reason is null once
 * the case is tombstoned.
 */
final class ListSensitivityChanges
{
    /**
     * @return list<array{id: string, from: string, to: string, reason: ?string, changed_by: string, changed_by_name: string, changed_role: string, changed_at: string}>
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            /** @var list<object{id: string, from_sensitivity: string, to_sensitivity: string, reason: ?string, changed_by: string, changed_by_name: string, changed_role: string, changed_at: string}> $rows */
            $rows = DB::select(
                'SELECT x.id, x.from_sensitivity, x.to_sensitivity, x.reason, x.changed_by, s.name AS changed_by_name, x.changed_role, x.changed_at
                 FROM cases.sensitivity_changes x JOIN access.staff_users s ON s.id = x.changed_by
                 WHERE x.case_id = ?::uuid
                 ORDER BY x.changed_at, x.id',
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'from' => $row->from_sensitivity,
                'to' => $row->to_sensitivity,
                'reason' => $row->reason,
                'changed_by' => $row->changed_by,
                'changed_by_name' => $row->changed_by_name,
                'changed_role' => $row->changed_role,
                'changed_at' => $row->changed_at,
            ], $rows);
        });
    }
}
