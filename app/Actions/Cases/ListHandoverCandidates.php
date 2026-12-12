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
 * The officers a case can be handed to, for a supervisor or the
 * independent queue (screen C05; issue #512; Q84). They are active staff
 * who may accept cases and see this one, other than the officer who has
 * it, listed by name. The rules are in cases.handover_candidates;
 * cases.hand_over_case still decides.
 */
final class ListHandoverCandidates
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
                'SELECT staff_user_id AS id, name FROM cases.handover_candidates(?::uuid)',
                [$caseId],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'hand_over_case', $caseId);
        }

        return array_column(array_map(fn (object $row): array => (array) $row, $rows), 'name', 'id');
    }
}
