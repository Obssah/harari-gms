<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The appellate officers a claimed appeal under review can be handed to,
 * for the Grievance Office head (screen C10; issue #504; Q59): those
 * eligible for the case (cases.appellate_eligible), other than the one
 * holding it, by name. The rules are in cases.appellate_candidates;
 * cases.reassign_appeal still decides.
 */
final class ListAppellateCandidates
{
    /**
     * @return array<string, string> staff id => name
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        if (! Str::isUuid($caseId)) {
            throw new CaseNotFound('No such case.');
        }

        try {
            /** @var list<object{id: string, name: string}> $rows */
            $rows = StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT id, name FROM cases.appellate_candidates(?::uuid)',
                [$caseId],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'reassign_appeal', $caseId);
        }

        return array_column(array_map(fn (object $row): array => (array) $row, $rows), 'name', 'id');
    }
}
