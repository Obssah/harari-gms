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
 * Sets or changes a case's category (T3 of staff-console-map.md; screens
 * C06 and C05; issue #1165; Q306). A triage officer, the independent
 * queue's handler, or a supervisor, office head or Grievance Office head
 * who can see the case may do it, while the case is open. Changing a
 * category needs a reason of 10 to 2000 characters; setting the first
 * one does not. Only a category the citizen site offers.
 *
 * The deadline does not move: the case keeps its SLA policy version
 * until a supervisor confirms the clock change (sla-escalation.md §2.3).
 * The rules are in cases.set_case_category.
 */
final class SetCategory
{
    /** The roles that set or change the category, most specific first, as in the database (Q306). */
    public const ROLES = ['triage_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head'];

    /**
     * @return string the change's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $categoryId, string $reason = '', ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.set_case_category(?::uuid, ?::uuid, ?, ?::inet)',
                [$caseId, $categoryId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

            throw match ($e->getCode()) {
                '22P02' => new InvalidArgumentException('Choose a category from the list.', previous: $e),
                '23503', '23514' => new InvalidArgumentException('That category is not offered on the citizen site: choose another.', previous: $e),
                '22023' => new InvalidArgumentException(str_contains($message, 'changing the category')
                    ? 'Changing the category needs a reason of 10 to 2000 characters.'
                    : (str_contains($message, 'choose a category') ? 'Choose a category.' : 'The reason has 10 to 2000 characters.'), previous: $e),
                '55000' => new TransitionNotAllowed(str_contains($message, 'already')
                    ? 'The case has this category already.'
                    : 'The category changes only on an open case.', previous: $e),
                default => TransitionErrors::map($e, 'set_case_category', $caseId),
            };
        }
    }
}
