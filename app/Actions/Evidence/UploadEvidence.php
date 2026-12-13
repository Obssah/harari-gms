<?php

namespace App\Actions\Evidence;

use App\Actions\Cases\TransitionErrors;
use App\Actions\Citizen\AddEvidence;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Evidence\EvidenceRefused;
use App\Domain\Evidence\EvidenceType;
use App\Domain\Evidence\StorageArea;
use App\Jobs\ScanEvidenceJob;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Support\Crypto\FieldCipher;
use App\Support\Crypto\ObjectCipher;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A member of staff adds a file or a scanned paper form to a case (C05
 * Evidence tab; staff-console-map.md §3.2 UploadEvidence; issue #214;
 * Q75). Only the case's assigned officer or a supervisor may, on an open
 * case they can see: evidence.staff_add_evidence checks that and writes
 * the row, the "uploaded" custody event naming them and the audit event.
 *
 * The bytes take the citizen's path (AddEvidence): the type comes from
 * the bytes, the SHA-256 is of the plaintext, the object is encrypted
 * before it leaves this process and waits in quarantine for the scan,
 * and the file name is P2-encrypted. If the row cannot be written, the
 * object is deleted again.
 */
final class UploadEvidence
{
    public function __construct(
        private readonly EvidenceStore $store,
        private readonly ObjectCipher $objects,
        private readonly FieldCipher $fields,
    ) {}

    /**
     * @return string the evidence item's id
     *
     * @throws EvidenceRefused|CaseNotFound|TransitionNotAllowed|TransitionRefused
     */
    public function handle(StaffUser $user, string $caseId, string $filename, #[\SensitiveParameter] string $bytes, EvidenceKind $kind = EvidenceKind::File, ?string $sourceIp = null): string
    {
        return $this->add(false, $user, $caseId, $filename, $bytes, $kind, $sourceIp);
    }

    /**
     * The clerk who filed the case at a desk adds the paper form's scan, or
     * a document the citizen brought, within 30 minutes of filing (C14 part
     * d; #574; Q176): intake.add_desk_evidence checks that.
     *
     * @return string the evidence item's id
     *
     * @throws EvidenceRefused|CaseNotFound|TransitionNotAllowed|TransitionRefused
     */
    public function atDesk(StaffUser $user, string $caseId, string $filename, #[\SensitiveParameter] string $bytes, EvidenceKind $kind = EvidenceKind::PaperScan, ?string $sourceIp = null): string
    {
        return $this->add(true, $user, $caseId, $filename, $bytes, $kind, $sourceIp);
    }

    /**
     * Seals the bytes into quarantine and records them, at the desk or on
     * the case; deletes the object again if the row cannot be written.
     *
     * @throws EvidenceRefused|CaseNotFound|TransitionNotAllowed|TransitionRefused
     */
    private function add(bool $desk, StaffUser $user, string $caseId, string $filename, #[\SensitiveParameter] string $bytes, EvidenceKind $kind, ?string $sourceIp): string
    {
        if ($kind === EvidenceKind::VoiceNote) {
            throw new EvidenceRefused('Staff add a file or a paper scan.');
        }

        $size = strlen($bytes);

        if ($size === 0 || $size > EvidenceLimits::MAX_BYTES) {
            throw new EvidenceRefused('A file is 1 byte to '.EvidenceLimits::MAX_BYTES.' bytes.');
        }

        $mimeType = EvidenceType::detect($bytes)
            ?? throw new EvidenceRefused('This type of file is not accepted.');

        $objectKey = bin2hex(random_bytes(32));
        $sealed = $this->objects->encrypt($bytes, $objectKey);
        $filenameEnc = $this->fields->encrypt(EvidenceLimits::cleanFilename($filename), AddEvidence::FILENAME_CONTEXT);

        $this->store->put(StorageArea::Quarantine, $objectKey, $sealed['ciphertext']);

        try {
            $id = StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                ($desk ? 'SELECT intake.add_desk_evidence' : 'SELECT evidence.staff_add_evidence')."(?::uuid, ?, ?, ?, ?, ?::bigint, decode(?, 'hex'), ?, ?::inet)",
                [$caseId, $kind->value, $objectKey, $filenameEnc, $mimeType, $size, hash('sha256', $bytes), $sealed['wrapped_dek'], $sourceIp],
            ));
        } catch (Throwable $e) {
            $this->store->delete(StorageArea::Quarantine, $objectKey);

            throw $e instanceof QueryException ? self::map($e, $caseId, $desk) : $e;
        }

        try {
            Bus::dispatch((new ScanEvidenceJob($id))->afterCommit());
        } catch (Throwable $e) {
            // The upload stands; the sweep finds the pending item later (issue #78).
            report($e);
        }

        return $id;
    }

    private static function map(QueryException $e, string $caseId, bool $desk): Throwable
    {
        return match ($e->getCode()) {
            '54000' => new EvidenceRefused($desk ? 'This filing already holds the most files the desk can add.' : 'This case already holds the most files staff can add.', previous: $e),
            '22023' => new EvidenceRefused('Staff add a file or a paper scan.', previous: $e),
            '42501' => new TransitionRefused($desk ? 'Only the clerk who filed the case adds its scan, within 30 minutes.' : 'Only the assigned officer or a supervisor adds evidence.', previous: $e),
            '55000' => new TransitionNotAllowed('A closed case takes no new evidence.', previous: $e),
            default => TransitionErrors::map($e, 'upload_evidence', $caseId),
        };
    }
}
