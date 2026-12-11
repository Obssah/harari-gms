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
 * The officer proposes how a case ends (T11; staff-console-map.md C09;
 * issue #236; Q86): an outcome code, what the citizen is told, in the
 * case language, what will be corrected, and an optional root-cause
 * code. A supervisor then approves (T12) or returns (T13) it. The rules
 * are in cases.propose_resolution and the state machine.
 */
final class ProposeResolution
{
    /**
     * @return string the proposal's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(
        StaffUser $user,
        string $caseId,
        string $role,
        string $outcomeCode,
        string $explanation,
        string $correctiveAction,
        ?string $rootCauseCode = null,
        ?string $sourceIp = null,
    ): string {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.propose_resolution(?::uuid, ?, ?, ?, ?, ?, ?::inet)',
                [$caseId, $role, $outcomeCode, $explanation, $correctiveAction, $rootCauseCode, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'propose_resolution', $caseId);
        }
    }
}
