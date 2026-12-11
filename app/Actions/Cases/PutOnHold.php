<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\HoldReason;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * T9: a supervisor or the queue handler puts a case on hold (screen C05;
 * issue #154). The public reason is a staff message in the case thread;
 * the review date is after today and at most 30 days ahead, and three
 * working days past it the case escalates to L1. The rules are in
 * cases.put_on_hold.
 */
final class PutOnHold
{
    /**
     * @param  DateTimeInterface  $reviewOn  the review date; only its date counts
     * @return string the hold's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(
        StaffUser $user,
        string $caseId,
        HoldReason $reason,
        string $publicReason,
        string $language,
        DateTimeInterface $reviewOn,
        ?string $sourceIp = null,
    ): string {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.put_on_hold(?::uuid, ?, ?, ?, ?::date, ?::inet)',
                [$caseId, $reason->value, $publicReason, $language, $reviewOn->format('Y-m-d'), $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'put_on_hold', $caseId);
        }
    }
}
