<?php

namespace App\Console\Commands;

use App\Actions\Cases\CheckExclusions;
use Illuminate\Console\Command;

/**
 * Nightly, on the worker (issue #665; threat model §6.8): every case's
 * exclusions derived again, and any drift repaired and audited.
 */
final class ExclusionsCheck extends Command
{
    protected $signature = 'gms:exclusions-check';

    protected $description = 'Re-check every case\'s exclusions, and repair and audit any drift.';

    public function handle(CheckExclusions $check): int
    {
        $run = $check->handle();
        $this->info("Checked {$run['cases_checked']} case(s); repaired {$run['cases_repaired']} ({$run['missing']} missing, {$run['extra']} extra).");

        return self::SUCCESS;
    }
}
