<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The open parties of a case, oldest first, for C05 and C06 (issue #226;
 * Q81): each office with its official's name, or none for "unknown
 * official". It runs in the staff RLS context, so a case the person
 * cannot see is not found. A party the filer named at T1 (A09; ADR-0035)
 * has no staff account, and may carry the filer's hint.
 */
final class ListReportedParties
{
    /**
     * @return list<array{id: string, office_id: string, office_name: string, official_id: ?string, official_name: ?string, is_unknown_official: bool, added_by: ?string, added_by_name: ?string, added_by_citizen: bool, added_role: string, added_at: string, hint: ?string}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT EXISTS (SELECT 1 FROM cases.cases WHERE id = ?::uuid)', [$caseId]) !== true) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{id: string, office_id: string, office_name: string, official_id: ?string, official_name: ?string, is_unknown_official: bool, added_by: ?string, added_by_name: ?string, added_by_citizen: bool, added_role: string, added_at: string, hint: ?string}> $rows */
            $rows = DB::select(
                'SELECT p.id, p.office_id, f.name AS office_name, p.official_id, o.display_name AS official_name, p.is_unknown_official,
                        p.added_by, s.name AS added_by_name, p.added_by_citizen, p.added_role, p.added_at, p.official_hint AS hint
                 FROM cases.case_parties p
                 JOIN directory.offices f ON f.id = p.office_id
                 LEFT JOIN directory.officials o ON o.id = p.official_id
                 LEFT JOIN access.staff_users s ON s.id = p.added_by
                 WHERE p.case_id = ?::uuid AND p.removed_at IS NULL
                 ORDER BY p.added_at, p.id',
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'office_id' => $row->office_id,
                'office_name' => $row->office_name,
                'official_id' => $row->official_id,
                'official_name' => $row->official_name,
                'is_unknown_official' => $row->is_unknown_official,
                'added_by' => $row->added_by,
                'added_by_name' => $row->added_by_name,
                'added_by_citizen' => $row->added_by_citizen,
                'added_role' => $row->added_role,
                'added_at' => $row->added_at,
                'hint' => $row->hint,
            ], $rows);
        });
    }
}
