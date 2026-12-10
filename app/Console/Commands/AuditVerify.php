<?php

namespace App\Console\Commands;

use App\Actions\Audit\VerifyAuditChain;
use Illuminate\Console\Command;

/**
 * Nightly, on the worker, and on demand (data-model.md §8). Exits with a
 * failure when anything does not hold, so the scheduler's alert fires.
 */
final class AuditVerify extends Command
{
    protected $signature = 'gms:audit-verify';

    protected $description = 'Verify the audit chain and every anchor.';

    public function handle(VerifyAuditChain $verify): int
    {
        $status = $verify->handle();

        if ($status->problem !== null) {
            $this->error("Chain broken at event {$status->firstBadId}: {$status->problem}.");
        }

        foreach ($status->anchorProblems as $problem) {
            $this->error($problem);
        }

        if (! $status->isSound()) {
            return self::FAILURE;
        }

        $this->info("Chain sound: {$status->checked} events, {$status->anchors} anchors.");

        return self::SUCCESS;
    }
}
