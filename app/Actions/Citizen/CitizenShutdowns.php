<?php

namespace App\Actions\Citizen;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The network shutdowns that paused a case's time limits, for its filer
 * (sla-escalation.md §7.5; issue #358; Q139). The rules are in
 * citizen.case_shutdowns: each shutdown in the case's life, oldest first,
 * with its start and end in Addis Ababa time, its kind and the key of its
 * public note. Never the staff reason or who declared it.
 */
final class CitizenShutdowns
{
    /**
     * @return list<array{started_at: string, ended_at: ?string, kind: string, note_key: string}>
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function list(string $caseId, string $proof): array
    {
        try {
            /** @var list<object{started_at: string, ended_at: ?string, kind: string, note_key: string}> $rows */
            $rows = DB::transaction(fn (): array => DB::select(
                'SELECT started_at, ended_at, kind, note_key FROM citizen.case_shutdowns(?::uuid, ?)',
                [$caseId, $proof],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'case_shutdowns');
        }

        return array_map(fn (object $row): array => [
            'started_at' => $row->started_at,
            'ended_at' => $row->ended_at,
            'kind' => $row->kind,
            'note_key' => $row->note_key,
        ], $rows);
    }
}
