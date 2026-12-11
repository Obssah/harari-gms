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
 * T7: a case officer or the queue handler asks the citizen for
 * information (screen C05b; issue #137). The question is a staff message
 * in the case thread, and the case and its clock wait for the answer.
 * The rules are in messaging.request_information; reminders and the
 * no-reply period follow (issues #150, #152).
 */
final class RequestInformation
{
    /**
     * @return string the information request's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $question, string $language, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT messaging.request_information(?::uuid, ?, ?, ?::inet)',
                [$caseId, $question, $language, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'request_information', $caseId);
        }
    }
}
