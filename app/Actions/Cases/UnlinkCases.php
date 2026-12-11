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
 * A supervisor removes a link between two cases, with a reason (screen
 * C08; issue #220; Q78). The link is kept, marked removed. The rules are
 * in cases.unlink_cases.
 */
final class UnlinkCases
{
    /**
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $linkId, string $reason, ?string $sourceIp = null): void
    {
        try {
            StaffContext::run($user->id, fn () => DB::select(
                'SELECT cases.unlink_cases(?::uuid, ?, ?::inet)',
                [$linkId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'unlink_cases');
        }
    }
}
