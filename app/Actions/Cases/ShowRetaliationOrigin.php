<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * For a retaliation follow-up case (screen A24; issue #327; LEG-45; Q124),
 * the case it follows, for staff who see the follow-up: the independent
 * queue, which may not see the original. Null for any other case.
 */
final class ShowRetaliationOrigin
{
    /**
     * @return array{case_id: string, reference: string, lead_office_id: ?string, closure_reason: ?string, closed_on: string, after_days: int, reported_at: string}|null
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): ?array
    {
        try {
            /** @var object{case_id: string, reference: string, lead_office_id: ?string, closure_reason: ?string, closed_on: string, after_days: int, reported_at: string}|null $row */
            $row = StaffContext::run($user->id, fn (): ?object => DB::selectOne(
                'SELECT case_id, reference, lead_office_id, closure_reason, closed_on::text AS closed_on, after_days, reported_at
                   FROM cases.retaliation_origin(?::uuid)',
                [$caseId],
            ));
        } catch (QueryException $e) {
            if ($e->getCode() === 'P0002') {
                throw new CaseNotFound('No such case.');
            }
            throw $e;
        }

        return $row === null ? null : [
            'case_id' => $row->case_id,
            'reference' => $row->reference,
            'lead_office_id' => $row->lead_office_id,
            'closure_reason' => $row->closure_reason,
            'closed_on' => $row->closed_on,
            'after_days' => $row->after_days,
            'reported_at' => $row->reported_at,
        ];
    }
}
