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

    protected $description = 'Apply the retention schedule: expired contacts, closed cases past their period, then old sender logs and staff alerts.';

    public function handle(ApplyRetention $retention): int
    {
        $result = $retention->handle();

        $this->info("Deleted {$result['contacts']} contact(s); reduced {$result['cases']} case(s); deleted {$result['objects']} object(s); deleted {$result['sender_notices']} notice(s), {$result['sender_attempts']} delivery attempt(s) and {$result['sender_reads']} contact read(s); deleted {$result['staff_alerts']} staff alert(s) and {$result['staff_alert_choices']} staff alert choice(s).");

        if ($result['object_failures'] > 0) {
            $this->error("{$result['object_failures']} object(s) could not be deleted from storage; their keys are destroyed.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
