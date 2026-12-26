<?php

namespace App\Console\Commands;

use App\Actions\Cases\CloseUnratedCases;
use Illuminate\Console\Command;

/**
 * Every 15 minutes, on the worker (issue #1171): closes the resolved cases
 * whose rating window has ended (T15).
 */
final class CloseUnrated extends Command
{
    protected $signature = 'gms:close-unrated';

    protected $description = 'Close resolved cases whose rating window has ended (T15).';

    public function handle(CloseUnratedCases $close): int
    {
        $this->info("Closed {$close->handle()} case(s) whose rating window ended.");

        return self::SUCCESS;
    }
}
