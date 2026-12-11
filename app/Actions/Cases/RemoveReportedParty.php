<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A supervisor removes a party named in error, with a reason (issue #226;
 * Q81). It needs a step-up for case.party_remove on the party's case,
 * because the official may see the case again. The rules are in
 * cases.remove_party.
 */
final class RemoveReportedParty
{
    public const STEP_UP_ACTION = 'case.party_remove';

    /**
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|StepUpRequired|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $partyId, string $reason, ?string $sourceIp = null): void
    {
        $caseId = null;

        try {
            StaffContext::run($user->id, function () use ($partyId, $reason, $sourceIp, &$caseId): void {
                // The step-up is for the party's case; staff read the parties of the cases they see.
                $found = DB::scalar('SELECT case_id FROM cases.case_parties WHERE id = ?::uuid', [$partyId]);
                $caseId = is_string($found) ? $found : null;

                DB::select('SELECT cases.remove_party(?::uuid, ?, ?::inet)', [$partyId, $reason, $sourceIp]);
            });
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'remove_party', $caseId, self::STEP_UP_ACTION);
        }
    }
}
