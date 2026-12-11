<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\ClosureReason;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The triage officer closes a case early (T4; staff-console-map.md C06;
 * issue #270; Q101): redirected, with a referral from the directory, or
 * not accepted, with what the citizen is told, in the case language. A
 * reason code goes with both. The rules are in cases.close_early and the
 * state machine; the citizen sees the referral or the explanation, and
 * may appeal (T16).
 */
final class CloseEarly
{
    /**
     * @return string the early closure's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(
        StaffUser $user,
        string $caseId,
        string $role,
        ClosureReason $closure,
        string $reasonCode,
        ?string $referralCode = null,
        ?string $explanation = null,
        ?string $sourceIp = null,
    ): string {
        if ($closure !== ClosureReason::Redirected && $closure !== ClosureReason::NotAccepted) {
            throw new InvalidArgumentException('A case closed early is redirected or not accepted.');
        }

        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.close_early(?::uuid, ?, ?, ?, ?, ?, ?::inet)',
                [$caseId, $role, $closure->value, $reasonCode, $referralCode, $explanation, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'close_early', $caseId);
        }
    }
}
