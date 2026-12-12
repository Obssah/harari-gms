<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The appeal on a case, if the citizen lodged one: the citizen's grounds,
 * the appellate officer who claimed it, and the decision with its written
 * reasons (screen C05, the appeal panel; issue #502). A case has at most
 * one appeal. It runs in the staff RLS context, so a case the person
 * cannot see, or is excluded from, is not found. A tombstoned case's
 * grounds and reasons are cleared, and show as null.
 */
final class ShowCaseAppeal
{
    /**
     * @return array{id: string, lodged_at: string, grounds_code: string, grounds: ?string, grounds_language: ?string, officer_id: ?string, officer_name: ?string, decision: ?string, decision_reasons: ?string, decision_language: ?string, decided_at: ?string}|null
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): ?array
    {
        if (! Str::isUuid($caseId)) {
            throw new CaseNotFound('No such case.');
        }

        return StaffContext::run($user->id, function () use ($caseId): ?array {
            if (DB::scalar('SELECT EXISTS (SELECT 1 FROM cases.cases WHERE id = ?::uuid)', [$caseId]) !== true) {
                throw new CaseNotFound('No such case.');
            }

            /** @var object{id: string, lodged_at: string, grounds_code: string, grounds: ?string, grounds_language: ?string, officer_id: ?string, officer_name: ?string, decision: ?string, decision_reasons: ?string, decision_language: ?string, decided_at: ?string}|null $row */
            $row = DB::selectOne(
                'SELECT a.id, a.lodged_at, a.grounds_code, a.grounds, a.grounds_language,
                        a.appellate_officer_id AS officer_id, s.name AS officer_name,
                        a.decision, a.decision_reasons, a.decision_language, a.decided_at
                 FROM cases.appeals a
                 LEFT JOIN access.staff_users s ON s.id = a.appellate_officer_id
                 WHERE a.case_id = ?::uuid',
                [$caseId],
            );

            return $row === null ? null : [
                'id' => $row->id,
                'lodged_at' => $row->lodged_at,
                'grounds_code' => $row->grounds_code,
                'grounds' => $row->grounds,
                'grounds_language' => $row->grounds_language,
                'officer_id' => $row->officer_id,
                'officer_name' => $row->officer_name,
                'decision' => $row->decision,
                'decision_reasons' => $row->decision_reasons,
                'decision_language' => $row->decision_language,
                'decided_at' => $row->decided_at,
            ];
        });
    }
}
