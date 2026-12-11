<?php

namespace App\Actions\Messaging;

use Illuminate\Support\Facades\DB;

/**
 * The staff alert queue run (issue #202; notifications.md §6; Q68, Q69),
 * every 15 minutes on the worker, as gms_worker: queues the content-free
 * staff.alert counts that are due (a daily digest from 07:00 local, or
 * immediate alerts at most once an hour; no SMS from 21:00 to 07:00).
 * The sender sends them.
 */
final class QueueStaffAlerts
{
    public function handle(): int
    {
        return (int) DB::transaction(fn () => DB::scalar('SELECT messaging.queue_staff_alerts()'));
    }
}
