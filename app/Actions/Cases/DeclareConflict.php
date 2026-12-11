<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A member of staff declares a conflict of interest on a case they can
 * see (screen C11; issue #218; domain-model.md §5 rule 5; Q77). It takes
 * effect at once: from then on the case is hidden from them, as from
 * anyone excluded, until a supervisor clears the declaration. The rules
 * are in cases.declare_conflict.
 */
final class DeclareConflict
{
    /**
     * @return string the declaration's id
     *
     * @throws CaseNotFound|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $reason, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.declare_conflict(?::uuid, ?, ?::inet)',
                [$caseId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'declare_conflict', $caseId);
        }
    }
}
