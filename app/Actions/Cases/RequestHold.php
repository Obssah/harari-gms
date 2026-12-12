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
 * A case officer asks for a hold on a case in investigation (screen C05;
 * staff-console-map.md T9; issue #364; Q142). A supervisor or the queue
 * handler then approves or declines it (DecideHoldRequest) from the C03
 * Approvals tab. The details are those of a hold; the rules are in
 * cases.request_hold.
 */
final class RequestHold
{
    /**
     * @param  DateTimeInterface  $reviewOn  the review date asked for; only its date counts
     * @return string the request's id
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
                'SELECT cases.request_hold(?::uuid, ?, ?, ?, ?::date, ?::inet)',
                [$caseId, $reason->value, $publicReason, $language, $reviewOn->format('Y-m-d'), $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'request_hold', $caseId);
        }
    }
}
