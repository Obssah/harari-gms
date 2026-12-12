<?php

namespace App\Console\Commands;

use App\Actions\Citizen\TidyAccountSessions;
use Illuminate\Console\Command;

/** Daily, on the worker (issue #374; Q147): deletes citizen sessions 30 days after they end. */
final class AccountSessionsTidy extends Command
{
    protected $signature = 'gms:account-sessions-tidy';

    protected $description = 'Delete citizen account sessions 30 days after they end.';

    public function handle(TidyAccountSessions $tidy): int
    {
        $this->info('Deleted '.$tidy().' sessions that ended over 30 days ago.');

        return self::SUCCESS;
    }
}
