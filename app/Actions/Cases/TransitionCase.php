<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\ClosureReason;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A staff member changes a case's state (domain-model.md §1.3). The rules
 * live in the database (cases.staff_transition): the state, the role, the
 * exclusion set, four-eyes, step-up, one appeal, the transfer cap and the
 * appellate officer. The function also writes the case.state_changed audit
 * event, in the same transaction. This class turns its refusals into
 * exceptions the staff site can show.
 *
 * Time periods (rating, appeal, no-reply, reopen) are checked by the
 * callers that know them, against cases.cases.state_changed_at.
 *
 * T7 (request_information), T9 (put_on_hold), T17 (uphold_appeal) and
 * T18 (dismiss_appeal) are refused here with InvalidArgumentException:
 * they need their details, through RequestInformation (#137), PutOnHold
 * (#154) and DecideAppeal (#176).
 *
 * T4 (close_early) and T11 (propose_resolution) run here but do not
 * commit without their details: use CloseEarly (#270) and
 * ProposeResolution (#236).
 */
final class TransitionCase
{
    /**
     * @return string the transition code, e.g. "T5"
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|StepUpRequired|InvalidArgumentException
     */
    public function handle(
        StaffUser $user,
        string $caseId,
        CaseAction $action,
        string $role,
        ?string $reasonCode = null,
        ?ClosureReason $closureReason = null,
        ?string $officeId = null,
        ?string $primaryCaseId = null,
        ?string $sourceIp = null,
    ): string {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.staff_transition(?::uuid, ?, ?, ?, ?, ?::uuid, ?::uuid, ?::inet)',
                [$caseId, $action->value, $role, $reasonCode, $closureReason?->value, $officeId, $primaryCaseId, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, $action->value, $caseId, $action->stepUpAction());
        }
    }
}
