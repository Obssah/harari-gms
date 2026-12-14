<?php

namespace App\Actions\Citizen;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * How many files the filer has added to their case, of how many, and
 * whether it still takes files (screen A12; issue #868; Q249).
 * citizen.case_files only counts; citizen.add_evidence still decides.
 */
final class CaseFiles
{
    /**
     * @return array{added: int, cap: int, open: bool}
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function handle(string $caseId, string $proof): array
    {
        try {
            /** @var object{added: int, cap: int, open: bool} $row */
            $row = DB::transaction(fn (): ?object => DB::selectOne(
                'SELECT added, cap, open FROM citizen.case_files(?::uuid, ?)',
                [$caseId, $proof],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'case_files');
        }

        return ['added' => $row->added, 'cap' => $row->cap, 'open' => $row->open];
    }
}
