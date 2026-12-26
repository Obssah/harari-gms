<?php

namespace App\Actions\Cases;

use Illuminate\Support\Facades\DB;

/**
 * T15 when the rating window ends (domain-model.md §1.3; sla-escalation.md
 * §1.2; issue #1171), every 15 minutes on the worker, as gms_worker:
 * closes the resolved cases whose rating window is over. The rules are in
 * cases.close_unrated_cases(); none closes while a shutdown is open.
 */
final class CloseUnratedCases
{
    public function handle(): int
    {
        return (int) DB::transaction(fn () => DB::scalar('SELECT cases.close_unrated_cases()'));
    }
}
