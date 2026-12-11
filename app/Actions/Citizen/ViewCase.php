<?php

namespace App\Actions\Citizen;

use App\Domain\Cases\CaseNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The filer's view of one case, holding its proof (screen A17; issue #112):
 * the public stage and its note, and the expected decision date (a local
 * Gregorian date, issue #129; the client shows it in the citizen's
 * calendar), never the internal state, internal notes, staff names or SLA
 * health. citizen.case_view decides what is shown; a merged case
 * shows its primary case's stage (domain-model.md §1.4, §1.5).
 *
 * While the resolution clock runs, the latest interim reply is shown too:
 * why the case needs more time and the new expected date (issue #162;
 * sla-escalation.md §3.3). expected_by moves only once an extension is
 * approved.
 *
 * Once the filer's appeal is decided, the decision is shown: upheld or
 * dismissed, the written reasons and their language, and the local date
 * of the decision (issue #178). Never the appellate officer.
 */
final class ViewCase
{
    /**
     * @return array{reference: string, public_stage: string, public_note: ?string, closure_reason: ?string, stage_since: string, expected_by: ?string, interim_reply: array{reason: string, explanation: string, language: string, new_date: string}|null, appeal_decision: array{decision: string, reasons: ?string, language: ?string, decided_on: string}|null}
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function handle(string $caseId, string $proof): array
    {
        try {
            // In its own transaction, as the other case actions: a refused
            // proof then leaves any outer transaction usable.
            $row = DB::transaction(fn () => $this->select($caseId, $proof));
        } catch (QueryException $e) {
            if ($e->getCode() === 'P0002') {
                throw new CaseNotFound('No such case.', previous: $e);
            }

            throw $e;
        }

        if ($row === null) {
            throw new CaseNotFound('No such case.');
        }

        return [
            'reference' => $row->reference,
            'public_stage' => $row->public_stage,
            'public_note' => $row->public_note,
            'closure_reason' => $row->closure_reason,
            'stage_since' => $row->stage_since,
            'expected_by' => $row->expected_by,
            'interim_reply' => $row->interim_reason === null || $row->interim_explanation === null
                || $row->interim_language === null || $row->interim_new_date === null ? null : [
                    'reason' => $row->interim_reason,
                    'explanation' => $row->interim_explanation,
                    'language' => $row->interim_language,
                    'new_date' => $row->interim_new_date,
                ],
            'appeal_decision' => $row->appeal_decision === null || $row->appeal_decided_on === null ? null : [
                'decision' => $row->appeal_decision,
                'reasons' => $row->appeal_reasons,
                'language' => $row->appeal_reasons_language,
                'decided_on' => $row->appeal_decided_on,
            ],
        ];
    }

    /**
     * @return object{reference: string, public_stage: string, public_note: ?string, closure_reason: ?string, stage_since: string, expected_by: ?string, interim_reason: ?string, interim_explanation: ?string, interim_language: ?string, interim_new_date: ?string, appeal_decision: ?string, appeal_reasons: ?string, appeal_reasons_language: ?string, appeal_decided_on: ?string}|null
     */
    private function select(string $caseId, string $proof): ?object
    {
        return DB::selectOne(
            'SELECT reference, public_stage, public_note, closure_reason, stage_since, expected_by,
                    interim_reason, interim_explanation, interim_language, interim_new_date,
                    appeal_decision, appeal_reasons, appeal_reasons_language, appeal_decided_on
             FROM citizen.case_view(?::uuid, ?)',
            [$caseId, $proof],
        );
    }
}
