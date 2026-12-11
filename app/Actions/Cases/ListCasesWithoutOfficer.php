<?php

namespace App\Actions\Cases;

use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The "Cases without an officer" list on D12 and the supervisor's queue
 * (issue #297; Q109): open cases the supervisor sees whose accepted
 * officer can no longer act on them, oldest acceptance first, and why.
 * The supervisor hands each one on with HandOverCase; nothing moves on
 * its own.
 */
final class ListCasesWithoutOfficer
{
    /**
     * @return list<array{case_id: string, reference: string, lead_office_id: ?string, office_name: ?string, state: string, officer_id: string, officer_name: ?string, accepted_at: string, why: string}>
     *
     * @throws TransitionRefused
     */
    public function handle(StaffUser $supervisor): array
    {
        try {
            /** @var list<object{case_id: string, reference: string, lead_office_id: ?string, office_name: ?string, state: string, officer_id: string, officer_name: ?string, accepted_at: string, why: string}> $rows */
            $rows = StaffContext::run($supervisor->id, fn (): array => DB::select(
                'SELECT w.case_id, w.reference, w.lead_office_id, o.name AS office_name, w.state, w.officer_id,
                        u.name AS officer_name, w.accepted_at, w.why
                 FROM cases.cases_without_officer() w
                 LEFT JOIN directory.offices o ON o.id = w.lead_office_id
                 LEFT JOIN access.staff_users u ON u.id = w.officer_id
                 ORDER BY w.accepted_at, w.reference',
            ));
        } catch (QueryException $e) {
            if ($e->getCode() === '42501') {
                throw new TransitionRefused('Only a supervisor sees the cases left without an officer.', previous: $e);
            }

            throw $e;
        }

        return array_map(fn (object $r): array => [
            'case_id' => $r->case_id,
            'reference' => $r->reference,
            'lead_office_id' => $r->lead_office_id,
            'office_name' => $r->office_name,
            'state' => $r->state,
            'officer_id' => $r->officer_id,
            'officer_name' => $r->officer_name,
            'accepted_at' => $r->accepted_at,
            'why' => $r->why,
        ], $rows);
    }
}
