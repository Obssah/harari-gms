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
            $message = $e->errorInfo[2] ?? $e->getMessage();

            throw match ($e->getCode()) {
                'P0002' => new CaseNotFound('No such case.', previous: $e),
                '55000' => new TransitionNotAllowed("{$action->value} is not allowed now.", previous: $e),
                '22023' => new InvalidArgumentException("{$action->value} is missing a value it needs.", previous: $e),
                '42501' => str_contains((string) $message, 'step-up required')
                    ? new StepUpRequired($action->stepUpAction(), $caseId)
                    : new TransitionRefused("You may not {$action->value} on this case.", previous: $e),
                '23514' => new TransitionRefused("You may not {$action->value} on this case.", previous: $e),
                default => $e,
            };
        }
    }
}
