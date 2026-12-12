<?php

namespace App\Console\Commands;

use App\Actions\Cases\AskRetaliationCheckins;
use Illuminate\Console\Command;

/**
 * Daily, on the worker (issue #327): a notice for each retaliation
 * check-in that has come due.
 */
final class RetaliationCheckins extends Command
{
    protected $signature = 'gms:retaliation-checkins';

    protected $description = 'Ask citizens the retaliation check-ins that have come due.';

    public function handle(AskRetaliationCheckins $ask): int
    {
        $this->info("Asked {$ask->handle()} check-in(s).");

        return self::SUCCESS;
    }
}
