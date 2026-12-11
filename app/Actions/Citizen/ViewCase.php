<?php

namespace App\Actions\Citizen;

use App\Actions\Directory\CitizenDirectory;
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
 *
 * While the filer's approved resolution stands, it is shown: the outcome
 * code, the explanation written for them and its language, the
 * corrective action and the local date of the approval (issue #238;
 * Q87). Never who proposed or approved it, nor the root-cause code.
 *
 * While the case stays closed early (T4), why is shown: the reason code,
 * the explanation written for the filer and its language, and the
 * referral, its name and opening hours in $locale where approved (issue
 * #270; Q101). Never who closed it.
 */
final class ViewCase
{
    /**
     * @return array{reference: string, public_stage: string, public_note: ?string, closure_reason: ?string, stage_since: string, expected_by: ?string, interim_reply: array{reason: string, explanation: string, language: string, new_date: string}|null, appeal_decision: array{decision: string, reasons: ?string, language: ?string, decided_on: string}|null, resolution: array{outcome: string, explanation: ?string, language: ?string, corrective_action: ?string, resolved_on: string}|null, early_closure: array{reason_code: string, explanation: ?string, language: ?string, referral: array{code: string, kind: string, name: string, name_lang: ?string, contact: string, hours: ?string, hours_lang: ?string}|null}|null}
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function handle(string $caseId, string $proof, string $locale = 'en'): array
    {
        try {
            // In its own transaction, as the other case actions: a refused
            // proof then leaves any outer transaction usable.
            $row = DB::transaction(fn () => $this->select($caseId, $proof, $locale));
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
            'resolution' => $row->resolution_outcome === null || $row->resolved_on === null ? null : [
                'outcome' => $row->resolution_outcome,
                'explanation' => $row->resolution_explanation,
                'language' => $row->resolution_language,
                'corrective_action' => $row->resolution_corrective_action,
                'resolved_on' => $row->resolved_on,
            ],
            'early_closure' => $row->early_reason_code === null ? null : [
                'reason_code' => $row->early_reason_code,
                'explanation' => $row->early_explanation,
                'language' => $row->early_language,
                'referral' => $row->referral_code === null || $row->referral_kind === null
                    || $row->referral_name === null || $row->referral_contact === null ? null : [
                        'code' => $row->referral_code,
                        'kind' => $row->referral_kind,
                        'name' => $row->referral_name,
                        'name_lang' => $row->referral_name_lang,
                        'contact' => $row->referral_contact,
                        'hours' => $row->referral_hours,
                        'hours_lang' => $row->referral_hours_lang,
                    ],
            ],
        ];
    }

    /**
     * @return object{reference: string, public_stage: string, public_note: ?string, closure_reason: ?string, stage_since: string, expected_by: ?string, interim_reason: ?string, interim_explanation: ?string, interim_language: ?string, interim_new_date: ?string, appeal_decision: ?string, appeal_reasons: ?string, appeal_reasons_language: ?string, appeal_decided_on: ?string, resolution_outcome: ?string, resolution_explanation: ?string, resolution_language: ?string, resolution_corrective_action: ?string, resolved_on: ?string, early_reason_code: ?string, early_explanation: ?string, early_language: ?string, referral_code: ?string, referral_kind: ?string, referral_name: ?string, referral_name_lang: ?string, referral_contact: ?string, referral_hours: ?string, referral_hours_lang: ?string}|null
     */
    private function select(string $caseId, string $proof, string $locale): ?object
    {
        return DB::selectOne(
            'SELECT reference, public_stage, public_note, closure_reason, stage_since, expected_by,
                    interim_reason, interim_explanation, interim_language, interim_new_date,
                    appeal_decision, appeal_reasons, appeal_reasons_language, appeal_decided_on,
                    resolution_outcome, resolution_explanation, resolution_language, resolution_corrective_action, resolved_on,
                    early_reason_code, early_explanation, early_language, referral_code, referral_kind,
                    referral_name, referral_name_lang, referral_contact, referral_hours, referral_hours_lang
             FROM citizen.case_view(?::uuid, ?, ?::text[])',
            [$caseId, $proof, CitizenDirectory::chain($locale)],
        );
    }
}
