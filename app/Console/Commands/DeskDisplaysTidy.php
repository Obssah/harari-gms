<?php

namespace App\Console\Commands;

use App\Actions\Intake\TidyDeskDisplays;
use Illuminate\Console\Command;

/**
 * Every ten minutes, on the worker (C14; ADR-0030; #623): sealed receipts
 * not taken in 10 minutes are wiped, and unused desk displays retired.
 */
final class DeskDisplaysTidy extends Command
{
    protected $signature = 'gms:desk-displays-tidy';

    protected $description = 'Wipe desk receipts not taken in 10 minutes and retire unused desk displays.';

    public function handle(TidyDeskDisplays $tidy): int
    {
        $this->info('Tidied '.$tidy().' desk receipt(s) and display(s).');

        return self::SUCCESS;
    }
}
