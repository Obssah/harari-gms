<?php

namespace App\Actions\Analytics;

use Illuminate\Support\Facades\DB;

/**
 * Builds last month's run of each live report schedule (C19; issue #313;
 * Q117), daily on the worker after the facts are rebuilt. A run is built
 * once per schedule and month, so later days find nothing to do. Returns
 * the number of runs made, built or skipped.
 */
final class BuildScheduledReports
{
    public function handle(): int
    {
        return (int) DB::scalar('SELECT analytics.build_reports()');
    }
}
