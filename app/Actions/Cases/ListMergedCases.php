<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The merges around a case, for its related cases on C05 (screen C08;
 * issue #321; Q121): the case it was merged into (T21), and the cases
 * merged into it, oldest merge first. It runs in the staff RLS context,
 * so a case the person cannot see is not found, a primary hidden from
 * them is shown as null, and a merged case hidden from them is left out.
 */
final class ListMergedCases
{
    /**
     * @return array{merged_into: array{case_id: string, reference: string, state: string}|null, merged_here: list<array{case_id: string, reference: string, closed_at: string}>}
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            /** @var object{primary_case_id: string|null}|null $case */
            $case = DB::selectOne('SELECT primary_case_id FROM cases.cases WHERE id = ?::uuid', [$caseId]);
            if ($case === null) {
                throw new CaseNotFound('No such case.');
            }

            $into = null;
            if ($case->primary_case_id !== null) {
                /** @var object{id: string, reference: string, state: string}|null $primary */
                $primary = DB::selectOne('SELECT id, reference, state FROM cases.cases WHERE id = ?::uuid', [$case->primary_case_id]);
                $into = $primary === null ? null : [
                    'case_id' => $primary->id,
                    'reference' => $primary->reference,
                    'state' => $primary->state,
                ];
            }

            /** @var list<object{id: string, reference: string, closed_at: string}> $rows */
            $rows = DB::select(
                'SELECT id, reference, closed_at FROM cases.cases WHERE primary_case_id = ?::uuid ORDER BY closed_at, id',
                [$caseId],
            );

            return [
                'merged_into' => $into,
                'merged_here' => array_map(fn (object $row): array => [
                    'case_id' => $row->id,
                    'reference' => $row->reference,
                    'closed_at' => $row->closed_at,
                ], $rows),
            ];
        });
    }
}
