<?php

namespace App\Actions\Citizen;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Evidence\EvidenceQuotaReached;
use App\Domain\Evidence\EvidenceRefused;
use App\Domain\Evidence\EvidenceType;
use App\Domain\Evidence\StorageArea;
use App\Jobs\ScanEvidenceJob;
use App\Ports\EvidenceStore;
use App\Support\Crypto\FieldCipher;
use App\Support\Crypto\ObjectCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The filer adds a file to their open case, holding its proof (A12,
 * data-model.md §3.5, issue #70).
 *
 * The bytes decide the type (EvidenceType); the SHA-256 is of the
 * plaintext, so staff can check it on download; the object is encrypted
 * before it leaves this process and lands in quarantine until the scanner
 * passes it. The file name is P2-encrypted. The row, its "uploaded"
 * custody event and the audit event are written together by
 * citizen.add_evidence; if that fails, the object is deleted again.
 */
final class AddEvidence
{
    public const FILENAME_CONTEXT = 'evidence.evidence_items.filename_enc';

    public function __construct(
        private readonly EvidenceStore $store,
        private readonly ObjectCipher $objects,
        private readonly FieldCipher $fields,
    ) {}

    /**
     * @return string the evidence item's id
     *
     * @throws EvidenceRefused|EvidenceQuotaReached|CaseNotFound|TransitionNotAllowed
     */
    public function handle(string $caseId, string $proof, string $filename, #[\SensitiveParameter] string $bytes, EvidenceKind $kind = EvidenceKind::File): string
    {
        $size = strlen($bytes);

        if ($size === 0 || $size > EvidenceLimits::MAX_BYTES) {
            throw new EvidenceRefused('A file is 1 byte to '.EvidenceLimits::MAX_BYTES.' bytes.');
        }

        $mimeType = EvidenceType::detect($bytes)
            ?? throw new EvidenceRefused('This type of file is not accepted.');

        $objectKey = bin2hex(random_bytes(32));
        $sealed = $this->objects->encrypt($bytes, $objectKey);
        $filenameEnc = $this->fields->encrypt(EvidenceLimits::cleanFilename($filename), self::FILENAME_CONTEXT);

        $this->store->put(StorageArea::Quarantine, $objectKey, $sealed['ciphertext']);

        try {
            $id = (string) DB::transaction(fn () => DB::scalar(
                "SELECT citizen.add_evidence(?::uuid, ?, ?, ?, ?, ?, ?::bigint, decode(?, 'hex'), ?)",
                [$caseId, $proof, $kind->value, $objectKey, $filenameEnc, $mimeType, $size, hash('sha256', $bytes), $sealed['wrapped_dek']],
            ));
        } catch (Throwable $e) {
            $this->store->delete(StorageArea::Quarantine, $objectKey);

            throw $e instanceof QueryException ? self::map($e) : $e;
        }

        $this->queueScan($id);

        return $id;
    }

    /**
     * Queues the scan once the item is committed (issue #78). The upload
     * stands even if the queue is down: the sweep finds the item later.
     */
    private function queueScan(string $id): void
    {
        try {
            Bus::dispatch((new ScanEvidenceJob($id))->afterCommit());
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function map(QueryException $e): Throwable
    {
        return match ($e->getCode()) {
            'P0002' => new CaseNotFound('No such case.', previous: $e),
            '55000' => new TransitionNotAllowed('A closed case takes no new evidence.', previous: $e),
            '54000' => new EvidenceRefused('This case already holds the most files allowed.', previous: $e),
            '53000' => new EvidenceQuotaReached('Citizen files have reached today\'s quota.', previous: $e),
            // A voice note while intake.voice_notes is off (ADR-0038; Q284): refused
            // as a type not taken, with no database cause, so the citizen site and
            // /api/v1 answer as they do for any type they do not accept.
            '0A000' => new EvidenceRefused('Voice notes are not taken now.'),
            default => $e,
        };
    }
}
