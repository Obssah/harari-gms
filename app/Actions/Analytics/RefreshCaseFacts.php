<?php

namespace App\Actions\Analytics;

use Illuminate\Support\Facades\DB;

/**
 * Rebuilds analytics.case_facts from the case tables (C17; issue #246;
 * Q91), nightly on the worker. Returns the number of facts.
 */
final class RefreshCaseFacts
{
    public function handle(): int
    {
        return (int) DB::scalar('SELECT analytics.refresh_case_facts()');
    }
}
