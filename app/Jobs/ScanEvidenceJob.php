<?php

namespace App\Jobs;

use App\Actions\Evidence\ScanEvidence;
use App\Domain\Evidence\EvidenceMissing;
use App\Domain\Evidence\EvidenceNotFound;
use App\Domain\Evidence\EvidenceNotReady;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Scans one evidence item on the worker (ADR-0011 step 3; issue #78).
 *
 * - The payload is the item's id and nothing else: no file, no name, no
 *   case.
 * - The scanner down (ScannerUnavailable): the job is retried with
 *   backoff for a day; the item stays pending and staff cannot open it.
 *   After that, the sweep queues it again.
 * - Already scanned (EvidenceNotReady): nothing to do.
 * - No such item, or its object is gone (EvidenceMissing): the job fails
 *   at once, for the failed-jobs list and the alert.
 * - One job per item at a time (ShouldBeUnique), so the sweep does not
 *   queue an item twice.
 */
final class ScanEvidenceJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const QUEUE = 'evidence-scan';

    /** Seconds before each retry; the last repeats. */
    public const BACKOFF = [30, 120, 600, 1800];

    public int $uniqueFor = 3600;

    public function __construct(public readonly string $evidenceId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return $this->evidenceId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return self::BACKOFF;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(ScanEvidence $scan): void
    {
        try {
            $scan->handle($this->evidenceId);
        } catch (EvidenceNotReady) {
            return;
        } catch (EvidenceNotFound|EvidenceMissing $e) {
            $this->fail($e);
        }
    }
}
