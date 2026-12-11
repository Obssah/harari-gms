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
 * Escalates a case by hand, with a reason (screen C07; issue #194;
 * sla-escalation.md §5; Q65). The case goes one level above both its own
 * level and the person's: an officer raises it to L1, a supervisor to L2
 * and an office head to L3. The alert skips excluded people, as on the
 * automatic ladder. The rules are in sla.escalate_manually.
 */
final class EscalateManually
{
    /**
     * @return int the case's level after the step
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $reason, ?string $sourceIp = null): int
    {
        try {
            return StaffContext::run($user->id, fn (): int => (int) DB::scalar(
                'SELECT sla.escalate_manually(?::uuid, ?, ?::inet)',
                [$caseId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'escalate_manually', $caseId);
        }
    }
}
