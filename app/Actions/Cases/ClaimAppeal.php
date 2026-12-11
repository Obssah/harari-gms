<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * An appellate officer claims an appeal under review from the Appeals
 * queue (screen C10; issue #174; Q59). Only the officer who claimed it
 * decides it (T17, T18). The rules are in cases.claim_appeal.
 */
final class ClaimAppeal
{
    /**
     * @return string the appeal's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused
     */
    public function handle(StaffUser $user, string $caseId, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.claim_appeal(?::uuid, ?::inet)',
                [$caseId, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'claim_appeal', $caseId);
        }
    }
}
