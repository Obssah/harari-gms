<?php

namespace App\Console\Commands;

use App\Actions\Audit\EnsureAuditPartitions;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

/**
 * Monthly, on the worker (issue #80). Fails when next year still has no
 * partition, so the scheduler's alert fires well before it is needed.
 */
final class AuditPartitions extends Command
{
    protected $signature = 'gms:audit-partitions {--years-ahead='.EnsureAuditPartitions::YEARS_AHEAD.' : years after this one to cover, 1 to 10}';

    protected $description = 'Make the yearly audit partitions ahead of time.';

    public function handle(EnsureAuditPartitions $ensure): int
    {
        try {
            $result = $ensure->handle((int) $this->option('years-ahead'));
        } catch (QueryException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($result['created'] as $name) {
            $this->info("Created audit.{$name}.");
        }

        if ($result['through'] <= (int) now('UTC')->format('Y')) {
            $this->error("Audit partitions only reach {$result['through']}.");

            return self::FAILURE;
        }

        $this->info("Audit partitions reach {$result['through']}.");

        return self::SUCCESS;
    }
}
