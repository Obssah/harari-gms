<?php

namespace App\Console\Commands;

use App\Actions\Analytics\BuildScheduledReports;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

/**
 * Daily, on the worker (issue #313; Q117): builds last month's scheduled
 * reports once the case facts are rebuilt.
 */
final class ReportsBuild extends Command
{
    protected $signature = 'gms:reports-build';

    protected $description = 'Build last month\'s run of each live report schedule.';

    public function handle(BuildScheduledReports $build): int
    {
        try {
            $runs = $build->handle();
        } catch (QueryException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Made {$runs} report runs.");

        return self::SUCCESS;
    }
}
