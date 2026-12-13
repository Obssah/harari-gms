<?php

namespace App\Actions\Cases;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * Conflict declarations (screen C11; issue #218; Q77), newest first: the
 * person's own, from the user menu, and for a supervisor those on the
 * cases they can see and those about the officials of the offices their
 * scope covers (issue #228; Q82). A declaration names a case or an
 * official, never both. With a case, only that case's; with an official,
 * only those about that official. It runs in the
 * staff RLS context, which decides what the person may read; a
 * declarer reads their own even though the case is hidden from them,
 * but never its reference or text.
 */
final class ListConflictDeclarations
{
    /**
     * @return list<array{id: string, case_id: ?string, official_id: ?string, official_name: ?string, staff_id: string, staff_name: string, reason: ?string, declared_at: string, cleared_by: ?string, cleared_at: ?string, clear_reason: ?string}>
     */
    public function handle(StaffUser $user, ?string $caseId = null, bool $openOnly = false, ?string $officialId = null): array
    {
        return StaffContext::run($user->id, function () use ($caseId, $openOnly, $officialId): array {
            /** @var list<object{id: string, case_id: ?string, official_id: ?string, official_name: ?string, staff_id: string, staff_name: string, reason: ?string, declared_at: string, cleared_by: ?string, cleared_at: ?string, clear_reason: ?string}> $rows */
            $rows = DB::select(
                'SELECT d.id, d.case_id, d.official_id, o.display_name AS official_name, d.staff_id, s.name AS staff_name,
                        d.reason, d.declared_at, d.cleared_by, d.cleared_at, d.clear_reason
                 FROM cases.conflict_declarations d JOIN access.staff_users s ON s.id = d.staff_id
                 LEFT JOIN directory.officials o ON o.id = d.official_id
                 WHERE (?::uuid IS NULL OR d.case_id = ?::uuid) AND (?::uuid IS NULL OR d.official_id = ?::uuid)
                   AND (NOT ?::boolean OR d.cleared_at IS NULL)
                 ORDER BY d.declared_at DESC, d.id DESC',
                [$caseId, $caseId, $officialId, $officialId, $openOnly ? 'true' : 'false'],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'case_id' => $row->case_id,
                'official_id' => $row->official_id,
                'official_name' => $row->official_name,
                'staff_id' => $row->staff_id,
                'staff_name' => $row->staff_name,
                'reason' => $row->reason,
                'declared_at' => $row->declared_at,
                'cleared_by' => $row->cleared_by,
                'cleared_at' => $row->cleared_at,
                'clear_reason' => $row->clear_reason,
            ], $rows);
        });
    }
}
