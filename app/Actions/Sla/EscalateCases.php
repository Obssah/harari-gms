<?php

namespace App\Actions\Sla;

use Illuminate\Support\Facades\DB;

/**
 * The escalation run (issue #127; sla-escalation.md §5), every 15 minutes
 * on the worker, as gms_worker. Each case is escalated in its own
 * transaction, so one failure leaves the others done.
 */
final class EscalateCases
{
    /**
     * @return array{cases: int, steps: int}
     */
    public function handle(): array
    {
        $before = $this->steps();
        $cases = 0;

        foreach (DB::select('SELECT sla.cases_to_escalate() AS id') as $row) {
            if (is_object($row) && property_exists($row, 'id') && is_string($row->id)) {
                $id = $row->id;
                DB::transaction(fn () => DB::select('SELECT sla.escalate(?::uuid)', [$id]));
                $cases++;
            }
        }

        return ['cases' => $cases, 'steps' => $this->steps() - $before];
    }

    private function steps(): int
    {
        return (int) DB::scalar('SELECT count(*) FROM sla.escalation_events');
    }
}
