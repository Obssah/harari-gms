<?php

namespace App\Actions\Sla;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A supervisor confirms a clock change after the case's category or
 * urgent flag changed (issue #198; sla-escalation.md §2.3; Q67). The case
 * takes the policy of its category and flag as it stood when the case was
 * registered, and its running clocks are recomputed from their start. The
 * rules are in sla.confirm_clock_change.
 */
final class ConfirmClockChange
{
    /**
     * @return string the id of the sla.policy_changes row
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $reason, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT sla.confirm_clock_change(?::uuid, ?, ?::inet)',
                [$caseId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'confirm_clock_change', $caseId);
        }
    }
}
