<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * A case's resolution proposals, oldest first, for the C09 page (issue
 * #236; Q86): the outcome, what the citizen is told and in which
 * language, the corrective action, the root-cause code, who proposed
 * it and who decided it. It runs in the staff RLS context, so it lists
 * only a case the person can see.
 */
final class ListResolutionProposals
{
    /**
     * @return list<array{id: string, outcome_code: string, citizen_explanation: ?string, explanation_locale: ?string, corrective_action: ?string, root_cause_code: ?string, proposed_by: string, proposed_by_name: ?string, proposed_at: string, decision: ?string, decided_by: ?string, decided_by_name: ?string, decided_at: ?string}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?::uuid', [$caseId]) !== 1) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{id: string, outcome_code: string, citizen_explanation: ?string, explanation_locale: ?string, corrective_action: ?string, root_cause_code: ?string, proposed_by: string, proposed_by_name: ?string, proposed_at: string, decision: ?string, decided_by: ?string, decided_by_name: ?string, decided_at: ?string}> $rows */
            $rows = DB::select(
                'SELECT p.id, p.outcome_code, p.citizen_explanation, p.explanation_locale, p.corrective_action, p.root_cause_code,
                        p.proposed_by, pb.name AS proposed_by_name, p.proposed_at, p.decision, p.decided_by, db.name AS decided_by_name, p.decided_at
                 FROM cases.resolution_proposals p
                 LEFT JOIN access.staff_users pb ON pb.id = p.proposed_by
                 LEFT JOIN access.staff_users db ON db.id = p.decided_by
                 WHERE p.case_id = ?::uuid
                 ORDER BY p.proposed_at, p.id',
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'outcome_code' => $row->outcome_code,
                'citizen_explanation' => $row->citizen_explanation,
                'explanation_locale' => $row->explanation_locale,
                'corrective_action' => $row->corrective_action,
                'root_cause_code' => $row->root_cause_code,
                'proposed_by' => $row->proposed_by,
                'proposed_by_name' => $row->proposed_by_name,
                'proposed_at' => $row->proposed_at,
                'decision' => $row->decision,
                'decided_by' => $row->decided_by,
                'decided_by_name' => $row->decided_by_name,
                'decided_at' => $row->decided_at,
            ], $rows);
        });
    }
}
