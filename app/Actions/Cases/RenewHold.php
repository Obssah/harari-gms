<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A supervisor or the queue handler gives a case on hold a later review
 * date (screen C05; issue #180; Q61), with a public note to the citizen
 * in the case thread. The new date is after today and the current one,
 * and at most 30 days ahead. The case stays on hold and its pause goes
 * on. The rules are in cases.renew_hold.
 */
final class RenewHold
{
    /**
     * @param  DateTimeInterface  $reviewOn  the new review date; only its date counts
     * @return string the new hold's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(
        StaffUser $user,
        string $caseId,
        string $publicNote,
        string $language,
        DateTimeInterface $reviewOn,
        ?string $sourceIp = null,
    ): string {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.renew_hold(?::uuid, ?, ?, ?::date, ?::inet)',
                [$caseId, $publicNote, $language, $reviewOn->format('Y-m-d'), $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'renew_hold', $caseId);
        }
    }
}
