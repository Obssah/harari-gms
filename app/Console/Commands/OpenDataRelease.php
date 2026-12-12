<?php

namespace App\Console\Commands;

use App\Actions\Analytics\OpenData;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

/**
 * Daily, on the worker (issue #333; Q127): freezes each complete month
 * that has no open-data release yet, once the case facts are rebuilt.
 */
final class OpenDataRelease extends Command
{
    protected $signature = 'gms:open-data-release';

    protected $description = 'Release each complete month of public statistics that has no open-data release yet.';

    public function handle(OpenData $openData): int
    {
        try {
            $releases = $openData->releaseDue();
        } catch (QueryException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Made {$releases} open-data releases.");

        return self::SUCCESS;
    }
}
