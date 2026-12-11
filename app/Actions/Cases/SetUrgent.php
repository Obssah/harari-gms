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
 * Marks a case urgent, with a reason (screens C06 and C05; issue #192;
 * sla-escalation.md §2.4). Triage, the officer or a role above them may
 * do it (Q64). Any breach on an urgent case goes to L3; the deadline does
 * not move until a supervisor confirms a clock change (§2.3). The rules are in cases.set_urgent.
 */
final class SetUrgent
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
                'SELECT cases.set_urgent(?::uuid, true, ?, ?::inet)',
                [$caseId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'set_urgent', $caseId);
        }
    }
}
