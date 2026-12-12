<?php

namespace App\Console\Commands;

use App\Actions\Messaging\SendHearingReminders;
use Illuminate\Console\Command;

/**
 * Every hour, on the worker (issue #352; Q136): reminds citizens of the
 * hearings that start within the next 24 hours.
 */
final class HearingReminders extends Command
{
    protected $signature = 'gms:hearing-reminders';

    protected $description = 'Remind citizens of their hearings the day before.';

    public function handle(SendHearingReminders $send): int
    {
        $this->info("Sent {$send->handle()} hearing reminder(s).");

        return self::SUCCESS;
    }
}
