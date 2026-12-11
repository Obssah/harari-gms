<?php

namespace App\Console\Commands;

use App\Actions\Messaging\SendInformationReminders;
use Illuminate\Console\Command;

/**
 * Every hour, on the worker (issue #150): sends the day-5 and day-10
 * reminders of open information requests.
 */
final class InformationReminders extends Command
{
    protected $signature = 'gms:information-reminders';

    protected $description = 'Remind citizens of open information requests.';

    public function handle(SendInformationReminders $send): int
    {
        $this->info("Sent {$send->handle()} reminder(s).");

        return self::SUCCESS;
    }
}
