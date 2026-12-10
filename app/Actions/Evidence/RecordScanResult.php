<?php

namespace App\Actions\Evidence;

use App\Domain\Evidence\EvidenceNotFound;
use App\Domain\Evidence\EvidenceNotReady;
use App\Domain\Evidence\StorageArea;
use App\Ports\EvidenceStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The worker records the scanner's verdict on a pending item (ADR-0011).
 * A clean object moves from quarantine to the evidence area in the same
 * transaction; a failed one stays in quarantine, where nothing serves it.
 * The move is safe to retry, so a commit that fails after the move leaves
 * nothing broken: the item is still pending and the next attempt passes.
 *
 * Runs as gms_worker. The scanner itself (ClamAV) and metadata stripping
 * come in a later issue; this records what they found.
 */
final class RecordScanResult
{
    public function __construct(private readonly EvidenceStore $store) {}

    /**
     * @throws EvidenceNotFound|EvidenceNotReady
     */
    public function handle(string $evidenceId, bool $clean, bool $metadataStripped = false): void
    {
        try {
            DB::transaction(function () use ($evidenceId, $clean, $metadataStripped): void {
                $objectKey = (string) DB::scalar(
                    'SELECT evidence.record_scan(?::uuid, ?::boolean, ?::boolean)',
                    [$evidenceId, $clean ? 'true' : 'false', $metadataStripped ? 'true' : 'false'],
                );

                if ($clean) {
                    $this->store->move(StorageArea::Quarantine, StorageArea::Evidence, $objectKey);
                }
            });
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'P0002' => new EvidenceNotFound('No such evidence.', previous: $e),
                '55000' => new EvidenceNotReady('This item was already scanned.', previous: $e),
                default => $e,
            };
        }
    }
}
