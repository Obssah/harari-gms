<?php

namespace App\Console\Commands;

use App\Actions\Intake\ExpireCallBacks;
use Illuminate\Console\Command;

/**
 * Daily, on the scheduler (ADR-0036 point 4; part c2; issue #1020): the
 * call-backs asked for by text are wiped after 14 days.
 */
final class CallBacksExpire extends Command
{
    protected $signature = 'gms:call-backs-expire';

    protected $description = 'Close the call-backs asked for by text that are older than 14 days, and wipe their numbers.';

    public function handle(ExpireCallBacks $expire): int
    {
        $this->info('Expired '.$expire().' call-back(s).');

        return self::SUCCESS;
    }
}
