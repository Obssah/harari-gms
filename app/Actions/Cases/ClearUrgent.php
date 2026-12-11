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
 * Removes the urgent flag, with a reason (screen C05; issue #192;
 * sla-escalation.md §2.4). It needs a supervisor or a role above them
 * (Q64). The deadline does not move until a supervisor confirms a clock
 * change (§2.3). The rules are in cases.set_urgent.
 */
final class ClearUrgent
{
    /**
     * @return string the change's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $reason, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.set_urgent(?::uuid, false, ?, ?::inet)',
                [$caseId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'clear_urgent', $caseId);
        }
    }
}
