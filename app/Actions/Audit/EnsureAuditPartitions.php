<?php

namespace App\Actions\Audit;

use Illuminate\Support\Facades\DB;

/**
 * Makes the yearly partitions of audit.events ahead of time (issue #80;
 * data-model.md §8). Runs monthly on the worker, as gms_worker; each new
 * partition is audited as audit.partition_created.
 */
final class EnsureAuditPartitions
{
    public const YEARS_AHEAD = 2;

    /**
     * @return array{created: list<string>, through: int}
     */
    public function handle(int $yearsAhead = self::YEARS_AHEAD): array
    {
        /** @var list<object{partition_name: string, created: bool}> $rows */
        $rows = DB::transaction(fn (): array => DB::select(
            'SELECT partition_name, created FROM audit.ensure_partitions(?)',
            [$yearsAhead],
        ));

        $created = array_values(array_map(
            fn (object $row): string => $row->partition_name,
            array_filter($rows, fn (object $row): bool => $row->created),
        ));

        return ['created' => $created, 'through' => (int) DB::scalar('SELECT audit.partitioned_through()')];
    }
}
