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
 * Names an office a case is about, with its official or "unknown
 * official" (null), on screen C06 or C05 (issue #226; domain-model.md §5;
 * Q81). Triage, the officer or a role above them may do it. The named
 * official and their direct line manager are excluded from the case at
 * once (Q35), which can include the person adding. The rules are in
 * cases.add_party.
 */
final class AddReportedParty
{
    /**
     * @return string the party's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $officeId, ?string $officialId, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.add_party(?::uuid, ?::uuid, ?::uuid, ?::inet)',
                [$caseId, $officeId, $officialId, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'add_party', $caseId);
        }
    }
}
