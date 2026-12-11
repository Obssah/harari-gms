<?php

namespace App\Console\Commands;

use App\Actions\Analytics\RefreshCaseFacts;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

/**
 * Nightly, on the worker (issue #246; Q91): rebuilds the facts the
 * executive dashboard reads.
 */
final class AnalyticsRefresh extends Command
{
    protected $signature = 'gms:analytics-refresh';

    protected $description = 'Rebuild the case facts behind the executive dashboard.';

    public function handle(RefreshCaseFacts $refresh): int
    {
        try {
            $facts = $refresh->handle();
        } catch (QueryException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Rebuilt {$facts} case facts.");

        return self::SUCCESS;
    }
}
