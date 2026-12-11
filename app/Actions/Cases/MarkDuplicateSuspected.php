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
 * Marks an open case as a suspected duplicate of another case, with a
 * reason (screen C06; issue #224; Q80). Triage, the officer or a role
 * above them may do it, when they can see both cases. The case gets the
 * flag duplicate_suspected. The rules are in cases.mark_duplicate_suspected.
 */
final class MarkDuplicateSuspected
{
    /**
     * @return string the suspicion's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $originalCaseId, string $reason, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.mark_duplicate_suspected(?::uuid, ?::uuid, ?, ?::inet)',
                [$caseId, $originalCaseId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'mark_duplicate_suspected', $caseId);
        }
    }
}
