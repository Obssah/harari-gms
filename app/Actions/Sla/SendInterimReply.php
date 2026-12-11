<?php

namespace App\Actions\Sla;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Sla\InterimReason;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The officer or supervisor tells the citizen why the case needs more
 * time and when they can expect an answer (sla-escalation.md §3; issue
 * #160). Nothing moves until ApproveExtension approves it. The rules are
 * in sla.send_interim_reply; the explanation's length and language are
 * checked by sla.interim_replies.
 */
final class SendInterimReply
{
    /**
     * @param  DateTimeInterface  $newDueDate  the new expected date; only its date counts
     * @return string the interim reply's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(
        StaffUser $user,
        string $caseId,
        InterimReason $reason,
        string $explanation,
        string $language,
        DateTimeInterface $newDueDate,
        ?string $sourceIp = null,
    ): string {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT sla.send_interim_reply(?::uuid, ?, ?, ?, ?::date, ?::inet)',
                [$caseId, $reason->value, $explanation, $language, $newDueDate->format('Y-m-d'), $sourceIp],
            ));
        } catch (QueryException $e) {
            // A table CHECK here can only be the explanation or its language.
            if ($e->getCode() === '23514') {
                throw new InvalidArgumentException('The explanation needs 10 to 2000 characters in a case language.', previous: $e);
            }

            throw TransitionErrors::map($e, 'send_interim_reply', $caseId);
        }
    }
}
