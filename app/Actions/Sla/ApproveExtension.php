<?php

namespace App\Actions\Sla;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Approves an interim reply as an extension, which moves the deadline
 * but never the original one (sla-escalation.md §1.3, §3.2; issue #160).
 * The first extension is the supervisor's; later ones are the office
 * head's or L3's and need a step-up for sla.extension_approve on the
 * reply's case. The officer who sent the reply never approves it. The
 * rules are in sla.approve_extension.
 */
final class ApproveExtension
{
    public const STEP_UP_ACTION = 'sla.extension_approve';

    /**
     * @return string the extension's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|StepUpRequired
     */
    public function handle(StaffUser $user, string $replyId, ?string $sourceIp = null): string
    {
        $caseId = null;

        try {
            return StaffContext::run($user->id, function () use ($replyId, $sourceIp, &$caseId): string {
                // The step-up is for the reply's case; staff see replies only on cases they see.
                $found = DB::scalar('SELECT case_id FROM sla.interim_replies WHERE id = ?::uuid', [$replyId]);
                $caseId = is_string($found) ? $found : null;

                return (string) DB::scalar('SELECT sla.approve_extension(?::uuid, ?::inet)', [$replyId, $sourceIp]);
            });
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'approve_extension', $caseId, self::STEP_UP_ACTION);
        }
    }
}
