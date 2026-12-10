<?php

namespace App\Actions\Evidence;

use App\Jobs\ScanEvidenceJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * Queues the scan again for evidence still pending after a while (issue
 * #78): the job was never queued (the queue was down at upload), or it
 * gave up while the scanner was down. Runs on the worker, as gms_worker.
 * An item whose job is still queued is not queued twice (ShouldBeUnique).
 */
final class SweepPendingScans
{
    public const OLDER_THAN_MINUTES = 15;

    public const BATCH = 500;

    /**
     * @return int the number of items queued
     */
    public function handle(int $olderThanMinutes = self::OLDER_THAN_MINUTES): int
    {
        /** @var list<object{id: string}> $pending */
        $pending = DB::select(
            'SELECT id FROM evidence.pending_scans(make_interval(mins => ?), ?) AS id',
            [max(0, $olderThanMinutes), self::BATCH],
        );

        foreach ($pending as $item) {
            Bus::dispatch(new ScanEvidenceJob($item->id));
        }

        return count($pending);
    }
}
