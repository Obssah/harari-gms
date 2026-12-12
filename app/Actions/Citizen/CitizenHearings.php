<?php

namespace App\Actions\Citizen;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The hearings of a case for its filer (C05e, A17; issue #348; Q134). The
 * rules are in citizen.case_hearings: when each starts, in Addis Ababa
 * time, where, and whether it is planned, held or cancelled. Never the
 * title, the outcome or who runs it.
 */
final class CitizenHearings
{
    /**
     * @return list<array{id: string, starts_at: string, place: ?string, status: string}>
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function list(string $caseId, string $proof): array
    {
        try {
            /** @var list<object{id: string, starts_at: string, place: ?string, status: string}> $rows */
            $rows = DB::transaction(fn (): array => DB::select(
                'SELECT id, starts_at, place, status FROM citizen.case_hearings(?::uuid, ?)',
                [$caseId, $proof],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'case_hearings');
        }

        return array_map(fn (object $row): array => [
            'id' => $row->id,
            'starts_at' => $row->starts_at,
            'place' => $row->place,
            'status' => $row->status,
        ], $rows);
    }
}
