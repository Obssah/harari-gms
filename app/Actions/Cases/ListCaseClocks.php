<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The SLA clocks on the case workspace's Overview tab (screen C05; issue
 * #396; Q157): each clock of a case the person can see, oldest first,
 * with the due time it has now (business days, holiday-aware, after
 * pauses and extensions), the share of its time used while it runs, and
 * whether it is paused now.
 */
final class ListCaseClocks
{
    /**
     * @return list<array{kind: string, generation: int, started_at: string, original_due_at: string, due_at: string, extension_days: int, used_pct: ?string, paused: bool, stopped_at: ?string, met_original: ?bool}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        try {
            /** @var list<object{kind: string, generation: int, started_at: string, original_due_at: string, due_at: string, extension_days: int, used_pct: ?string, paused: bool, stopped_at: ?string, met_original: ?bool}> $rows */
            $rows = StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT kind, generation, started_at, original_due_at, due_at, extension_days, used_pct, paused, stopped_at, met_original
                 FROM sla.case_clock_view(?::uuid)',
                [$caseId],
            ));
        } catch (QueryException $e) {
            if ($e->getCode() === 'P0002') {
                throw new CaseNotFound('No such case.', previous: $e);
            }
            throw $e;
        }

        return array_map(fn (object $row): array => [
            'kind' => $row->kind,
            'generation' => $row->generation,
            'started_at' => $row->started_at,
            'original_due_at' => $row->original_due_at,
            'due_at' => $row->due_at,
            'extension_days' => $row->extension_days,
            'used_pct' => $row->used_pct,
            'paused' => $row->paused,
            'stopped_at' => $row->stopped_at,
            'met_original' => $row->met_original,
        ], $rows);
    }
}
