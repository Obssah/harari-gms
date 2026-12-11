<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A supervisor clears a conflict declaration, with a reason, so the
 * declarer sees the case again (screen C11; issue #218; Q77). It needs a
 * step-up for conflict.clear on the declaration's case; for a
 * declaration about an official (issue #228; Q82), a step-up that names
 * no case, by a supervisor whose scope covers the official's office. The
 * declarer never clears their own. The rules are in cases.clear_conflict.
 */
final class ClearConflict
{
    public const STEP_UP_ACTION = 'conflict.clear';

    /**
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|StepUpRequired|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $declarationId, string $reason, ?string $sourceIp = null): void
    {
        $caseId = null;

        try {
            StaffContext::run($user->id, function () use ($declarationId, $reason, $sourceIp, &$caseId): void {
                // The step-up is for the declaration's case, or no case for one about an official.
                $found = DB::scalar('SELECT case_id FROM cases.conflict_declarations WHERE id = ?::uuid', [$declarationId]);
                $caseId = is_string($found) ? $found : null;

                DB::select('SELECT cases.clear_conflict(?::uuid, ?, ?::inet)', [$declarationId, $reason, $sourceIp]);
            });
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'clear_conflict', $caseId, self::STEP_UP_ACTION);
        }
    }
}
