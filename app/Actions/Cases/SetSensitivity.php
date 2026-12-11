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
 * Changes a case's sensitivity, with a reason (screen C06; issue #222;
 * Q79). Triage, the officer or a role above them raise it; lowering it,
 * or moving it between sea_sh and senior_official, needs a supervisor or
 * above and a step-up for case.sensitivity_lower (domain-model.md §3
 * rule 5). A senior_official case goes to the independent queue at once.
 * The rules are in cases.set_sensitivity.
 */
final class SetSensitivity
{
    public const STEP_UP_ACTION = 'case.sensitivity_lower';

    /** The levels, lowest first; sea_sh and senior_official rank alike. */
    public const LEVELS = ['normal', 'sensitive', 'sea_sh', 'senior_official'];

    /**
     * @return string the change's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|StepUpRequired|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $sensitivity, string $reason, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.set_sensitivity(?::uuid, ?, ?, ?::inet)',
                [$caseId, $sensitivity, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'set_sensitivity', $caseId, self::STEP_UP_ACTION);
        }
    }
}
