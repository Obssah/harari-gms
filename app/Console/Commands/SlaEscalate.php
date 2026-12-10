<?php

namespace App\Console\Commands;

use App\Actions\Sla\EscalateCases;
use Illuminate\Console\Command;

/**
 * Every 15 minutes, on the worker (issue #127): raises or resets the
 * escalation level of each case with a running clock, and alerts.
 */
final class SlaEscalate extends Command
{
    protected $signature = 'gms:sla-escalate';

    protected $description = 'Escalate cases along the SLA ladder.';

    public function handle(EscalateCases $escalate): int
    {
        $result = $escalate->handle();
        $this->info("Checked {$result['cases']} case(s); {$result['steps']} escalation step(s).");

        return self::SUCCESS;
    }
}
