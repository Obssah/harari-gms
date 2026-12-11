<?php

namespace App\Console\Commands;

use App\Actions\Messaging\QueueStaffAlerts;
use Illuminate\Console\Command;

/**
 * Every 15 minutes, on the worker (issue #202): queues the staff alerts
 * that are due, by each person's choice (Q68, Q69).
 */
final class StaffAlertsQueue extends Command
{
    protected $signature = 'gms:staff-alerts-queue';

    protected $description = 'Queue the due content-free staff alerts.';

    public function handle(QueueStaffAlerts $queue): int
    {
        $this->info("Queued {$queue->handle()} staff alert(s).");

        return self::SUCCESS;
    }
}
