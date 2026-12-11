<?php

namespace App\Actions\Evidence;

use App\Actions\Citizen\AddEvidence;
use App\Domain\Evidence\EvidenceAccess;
use App\Domain\Evidence\EvidenceAccessRefused;
use App\Domain\Evidence\EvidenceNotFound;
use App\Domain\Evidence\EvidenceNotReady;
use App\Domain\Evidence\EvidenceTampered;
use App\Domain\Evidence\OpenedEvidence;
use App\Domain\Evidence\StorageArea;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Support\Auth\StepUpRequired;
use App\Support\Crypto\FieldCipher;
use App\Support\Crypto\ObjectCipher;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A member of staff views or downloads a clean item on a case they can
 * see (C08 evidence tab, data-model.md §3.5): the assigned officer, a
 * supervisor, or the appellate officer who holds the case's appeal (Q76). A view opens the safe copy
 * (an image without metadata); a download opens the original and needs a
 * step-up grant (ADR-0011). evidence.record_access checks visibility and
 * scan status, spends the grant, and writes the custody and audit events;
 * this class then fetches the object, decrypts it and checks it against
 * its SHA-256. The custody event stands even if that check fails: the
 * attempt happened.
 */
final class OpenEvidence
{
    public function __construct(
        private readonly EvidenceStore $store,
        private readonly ObjectCipher $objects,
        private readonly FieldCipher $fields,
    ) {}

    /**
     * @throws EvidenceNotFound|EvidenceAccessRefused|EvidenceNotReady|EvidenceTampered|StepUpRequired
     */
    public function handle(StaffUser $user, string $evidenceId, EvidenceAccess $access, ?string $reason = null, ?string $sourceIp = null): OpenedEvidence
    {
        try {
            /** @var object{copy: string, object_key: string, wrapped_dek: string, filename_enc: string, mime_type: string, sha256: string} $row */
            $row = StaffContext::run($user->id, fn (): object => DB::selectOne(
                "SELECT copy, object_key, wrapped_dek, filename_enc, mime_type, encode(sha256, 'hex') AS sha256
                 FROM evidence.record_access(?::uuid, ?, ?, ?::inet)",
                [$evidenceId, $access->value, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

            throw match (true) {
                $e->getCode() === 'P0002' => new EvidenceNotFound('No such evidence.', previous: $e),
                $e->getCode() === '55000' => new EvidenceNotReady(str_contains($message, 'no safe copy')
                    ? 'This item has no safe copy to view; download the original.'
                    : 'This item has not passed the scan.', previous: $e),
                $e->getCode() === '42501' && str_contains($message, 'step-up required') => new StepUpRequired(EvidenceAccess::STEP_UP_ACTION, null),
                $e->getCode() === '42501' => new EvidenceAccessRefused('Only the assigned officer, a supervisor or the appellate officer opens evidence.', previous: $e),
                default => $e,
            };
        }

        $bytes = $this->objects->decrypt($this->store->get(StorageArea::Evidence, $row->object_key), $row->wrapped_dek, $row->object_key);

        if (! hash_equals($row->sha256, hash('sha256', $bytes))) {
            throw new EvidenceTampered('The object differs from the one uploaded.');
        }

        return new OpenedEvidence(
            filename: $this->fields->decrypt($row->filename_enc, AddEvidence::FILENAME_CONTEXT),
            mimeType: $row->mime_type,
            bytes: $bytes,
            sha256: $row->sha256,
            isOriginal: $row->copy === 'original',
        );
    }
}
