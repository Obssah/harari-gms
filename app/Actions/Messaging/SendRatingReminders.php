<?php

namespace App\Actions\Messaging;

use Illuminate\Support\Facades\DB;

/**
 * The rating reminder run (issue #356; Q138), every hour on the worker,
 * as gms_worker: reminds the citizen, once per decision, that the rating
 * window ends within 3 days. The notice goes through the outbox.
 */
final class SendRatingReminders
{
    public function handle(): int
    {
        return (int) DB::transaction(fn () => DB::scalar('SELECT messaging.send_rating_reminders()'));
    }
}
