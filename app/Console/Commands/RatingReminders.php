<?php

namespace App\Console\Commands;

use App\Actions\Messaging\SendRatingReminders;
use Illuminate\Console\Command;

/**
 * Every hour, on the worker (issue #356; Q138): reminds citizens that the
 * rating window of their decision ends within 3 days.
 */
final class RatingReminders extends Command
{
    protected $signature = 'gms:rating-reminders';

    protected $description = 'Remind citizens that the rating window ends in 3 days.';

    public function handle(SendRatingReminders $send): int
    {
        $this->info("Sent {$send->handle()} rating reminder(s).");

        return self::SUCCESS;
    }
}
