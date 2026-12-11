<?php

namespace App\Actions\Messaging;

use Illuminate\Support\Facades\DB;

/**
 * The reminder run (issue #150; sla-escalation.md §2.4), every hour on
 * the worker, as gms_worker: reminds the citizen of an open information
 * request on day 5 and day 10. The notices go through the outbox.
 */
final class SendInformationReminders
{
    public function handle(): int
    {
        return (int) DB::transaction(fn () => DB::scalar('SELECT messaging.send_information_reminders()'));
    }
}
