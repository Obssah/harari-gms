<?php

namespace App\Console\Commands;

use App\Actions\Audit\ApplyRetention;
use Illuminate\Console\Command;

/**
 * Daily, on the worker (issue #84; data-model.md §9).
 */
final class Retention extends Command
{
    protected $signature = 'gms:retention';

    protected $description = 'Apply the retention schedule: expired contacts, then closed cases past their period.';

    public function handle(ApplyRetention $retention): int
    {
        $result = $retention->handle();

        $this->info("Deleted {$result['contacts']} contact(s); reduced {$result['cases']} case(s); deleted {$result['objects']} object(s).");

        if ($result['object_failures'] > 0) {
            $this->error("{$result['object_failures']} object(s) could not be deleted from storage; their keys are destroyed.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
