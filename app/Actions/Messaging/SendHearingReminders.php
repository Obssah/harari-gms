<?php

namespace App\Actions\Messaging;

use Illuminate\Support\Facades\DB;

/**
 * The hearing reminder run (issue #352; Q136), every hour on the worker,
 * as gms_worker: reminds the citizen of a hearing that starts within the
 * next 24 hours, once. The notice goes through the outbox.
 */
final class SendHearingReminders
{
    public function handle(): int
    {
        return (int) DB::transaction(fn () => DB::scalar('SELECT messaging.send_hearing_reminders()'));
    }
}
