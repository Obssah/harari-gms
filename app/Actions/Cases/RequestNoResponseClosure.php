<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A case officer asks to close a case for no response (screen C05;
 * staff-console-map.md T20; issue #366; Q143), once the no-reply period
 * and the reminders have passed. A supervisor or the queue handler then
 * approves or declines it (DecideNoResponseRequest) from the C03
 * Approvals tab. The rules are in cases.request_no_response_closure.
 */
final class RequestNoResponseClosure
{
    /**
     * @return string the request's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused
     */
    public function handle(StaffUser $user, string $caseId, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.request_no_response_closure(?::uuid, ?::inet)',
                [$caseId, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'request_no_response_closure', $caseId);
        }
    }
}
