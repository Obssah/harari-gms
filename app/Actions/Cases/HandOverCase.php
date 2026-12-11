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
 * A supervisor hands a case to another officer of the same office, with
 * a reason: when the officer leaves, is away, or has declared a conflict
 * on the case (issue #232; Q77; Q84). The state, the lead office and the
 * clocks stay as they are; the new officer has the case at once. The
 * rules are in cases.hand_over_case.
 */
final class HandOverCase
{
    /**
     * @return string the handover's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $officerId, string $reason, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.hand_over_case(?::uuid, ?::uuid, ?, ?::inet)',
                [$caseId, $officerId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'hand_over_case', $caseId);
        }
    }
}
