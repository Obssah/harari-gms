<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The case workspace's Overview tab (screen C05; issue #396; Q157): the
 * internal state beside the public stage the citizen sees, how the case
 * was filed, its office and officer, its SLA health and the flags to see
 * first, for whoever can see the case. The filer and the map point are
 * not part of it.
 *
 * @phpstan-type Overview array{
 *     id: string, reference: string, state: string, public_stage: string, state_changed_at: string, closure_reason: ?string,
 *     primary_case_id: ?string, sensitivity: string, channel: ?string, filed_by: string, identity_mode: ?string, locale: ?string,
 *     is_urgent: bool, escalation_level: int, transfer_count: int, appeal_count: int,
 *     category_id: ?string, lead_office_id: ?string, lead_office_name: ?string,
 *     assigned_office_id: ?string, officer_id: ?string, officer_name: ?string, accepted_at: ?string,
 *     sla_health: ?string, consent_missing: bool, duplicate_suspected: bool, created_at: string
 * }
 */
final class ShowCaseOverview
{
    /**
     * @return Overview
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        try {
            /** @var object{id: string, reference: string, state: string, public_stage: string, state_changed_at: string, closure_reason: ?string, primary_case_id: ?string, sensitivity: string, channel: ?string, filed_by: string, identity_mode: ?string, locale: ?string, is_urgent: bool, escalation_level: int, transfer_count: int, appeal_count: int, category_id: ?string, lead_office_id: ?string, lead_office_name: ?string, assigned_office_id: ?string, officer_id: ?string, officer_name: ?string, accepted_at: ?string, sla_health: ?string, consent_missing: bool, duplicate_suspected: bool, created_at: string} $row */
            $row = StaffContext::run($user->id, fn (): ?object => DB::selectOne(
                'SELECT * FROM cases.case_overview(?::uuid)',
                [$caseId],
            ));
        } catch (QueryException $e) {
            if ($e->getCode() === 'P0002') {
                throw new CaseNotFound('No such case.', previous: $e);
            }
            throw $e;
        }

        return [
            'id' => $row->id,
            'reference' => $row->reference,
            'state' => $row->state,
            'public_stage' => $row->public_stage,
            'state_changed_at' => $row->state_changed_at,
            'closure_reason' => $row->closure_reason,
            'primary_case_id' => $row->primary_case_id,
            'sensitivity' => $row->sensitivity,
            'channel' => $row->channel,
            'filed_by' => $row->filed_by,
            'identity_mode' => $row->identity_mode,
            'locale' => $row->locale,
            'is_urgent' => $row->is_urgent,
            'escalation_level' => $row->escalation_level,
            'transfer_count' => $row->transfer_count,
            'appeal_count' => $row->appeal_count,
            'category_id' => $row->category_id,
            'lead_office_id' => $row->lead_office_id,
            'lead_office_name' => $row->lead_office_name,
            'assigned_office_id' => $row->assigned_office_id,
            'officer_id' => $row->officer_id,
            'officer_name' => $row->officer_name,
            'accepted_at' => $row->accepted_at,
            'sla_health' => $row->sla_health,
            'consent_missing' => $row->consent_missing,
            'duplicate_suspected' => $row->duplicate_suspected,
            'created_at' => $row->created_at,
        ];
    }
}
