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
 * A supervisor clears a suspected duplicate, with a reason (screen C06;
 * issue #224; Q80). The case loses the flag duplicate_suspected once no
 * open suspicion is left. The rules are in cases.clear_duplicate_suspicion.
 */
final class ClearDuplicateSuspicion
{
    /**
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $suspicionId, string $reason, ?string $sourceIp = null): void
    {
        try {
            StaffContext::run($user->id, fn () => DB::select(
                'SELECT cases.clear_duplicate_suspicion(?::uuid, ?, ?::inet)',
                [$suspicionId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'clear_duplicate_suspicion');
        }
    }
}
