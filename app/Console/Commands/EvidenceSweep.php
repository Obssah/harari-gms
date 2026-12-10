<?php

namespace App\Console\Commands;

use App\Actions\Evidence\SweepPendingScans;
use Illuminate\Console\Command;

/**
 * Every 15 minutes, on the worker (issue #78): queues the scan again for
 * evidence still pending.
 */
final class EvidenceSweep extends Command
{
    protected $signature = 'gms:evidence-sweep {--older-than='.SweepPendingScans::OLDER_THAN_MINUTES.' : minutes an item has been pending}';

    protected $description = 'Queue the scan again for evidence still pending.';

    public function handle(SweepPendingScans $sweep): int
    {
        $count = $sweep->handle((int) $this->option('older-than'));
        $this->info("Queued {$count} pending item(s) for scanning.");

        return self::SUCCESS;
    }
}
