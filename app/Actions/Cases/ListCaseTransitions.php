<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The state changes a staff member may offer on a case (screen C05; issue
 * #464): the staff rows of cases.transition_rules from the case's current
 * state whose roles the person holds, each with the role they would act
 * in (sla.staff_acts_as, the rule's own order) and what else it needs.
 * It runs in the staff RLS context, so a case the person cannot see is
 * not found. It only offers: cases.staff_transition still decides
 * (exclusions, the assignee, four-eyes, step-up, the periods).
 */
final class ListCaseTransitions
{
    /**
     * @return list<array{action: string, code: string, role: string, needs_reason: bool, needs_office: bool, needs_step_up: bool}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT EXISTS (SELECT 1 FROM cases.cases WHERE id = ?::uuid)', [$caseId]) !== true) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{action: string, code: string, role: string, needs_reason: bool, needs_office: bool, needs_step_up: bool}> $rows */
            $rows = DB::select(
                "SELECT r.action, r.code, t.role, r.needs_reason, r.needs_office, r.needs_step_up
                 FROM cases.cases c
                 JOIN cases.transition_rules r ON r.from_state = c.state AND r.actor_kind = 'staff'
                 CROSS JOIN LATERAL (SELECT sla.staff_acts_as(r.roles) AS role) t
                 WHERE c.id = ?::uuid AND t.role IS NOT NULL
                 ORDER BY substring(r.code FROM 2)::int",
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'action' => $row->action,
                'code' => $row->code,
                'role' => $row->role,
                'needs_reason' => $row->needs_reason,
                'needs_office' => $row->needs_office,
                'needs_step_up' => $row->needs_step_up,
            ], $rows);
        });
    }
}
