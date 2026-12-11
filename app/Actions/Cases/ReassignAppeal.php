<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The Grievance Office head hands a claimed appeal under review to another
 * eligible appellate officer (issue #174; Q59), for example when the
 * first one has left. The rules are in cases.reassign_appeal.
 */
final class ReassignAppeal
{
    /**
     * @return string the appeal's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, StaffUser $officer, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.reassign_appeal(?::uuid, ?::uuid, ?::inet)',
                [$caseId, $officer->id, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'reassign_appeal', $caseId);
        }
    }
}
