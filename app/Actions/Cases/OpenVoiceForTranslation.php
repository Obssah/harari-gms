<?php

namespace App\Actions\Cases;

use App\Domain\Evidence\EvidenceNotFound;
use App\Domain\Evidence\EvidenceNotReady;
use App\Domain\Evidence\EvidenceTampered;
use App\Domain\Evidence\OpenedEvidence;
use App\Domain\Evidence\StorageArea;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Support\Crypto\ObjectCipher;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A translator listens to the voice note of an open request in their
 * language (ADR-0038 part c2; issue #973; Q287): the safe copy only, never
 * the original, and never the case. cases.open_voice_for_translation checks
 * the request and the translator, and writes the custody and audit events;
 * this class then fetches the object, decrypts it and checks it against
 * its SHA-256, as OpenEvidence does.
 */
final class OpenVoiceForTranslation
{
    public function __construct(
        private readonly EvidenceStore $store,
        private readonly ObjectCipher $objects,
    ) {}

    /**
     * @throws EvidenceNotFound|EvidenceNotReady|EvidenceTampered
     */
    public function handle(StaffUser $user, string $requestId, ?string $sourceIp = null): OpenedEvidence
    {
        try {
            /** @var object{object_key: string, wrapped_dek: string, mime_type: string, sha256: string} $row */
            $row = StaffContext::run($user->id, fn (): object => DB::selectOne(
                "SELECT object_key, wrapped_dek, mime_type, encode(sha256, 'hex') AS sha256 FROM cases.open_voice_for_translation(?::uuid, ?::inet)",
                [$requestId, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'P0002' => new EvidenceNotFound('No such voice note to translate.', previous: $e),
                '55000' => new EvidenceNotReady('This voice note is already translated.', previous: $e),
                default => $e,
            };
        }

        $bytes = $this->objects->decrypt($this->store->get(StorageArea::Evidence, $row->object_key), $row->wrapped_dek, $row->object_key);
        if (! hash_equals($row->sha256, hash('sha256', $bytes))) {
            throw new EvidenceTampered('The object differs from the one uploaded.');
        }

        return new OpenedEvidence(
            filename: 'voice-note.ogg',
            mimeType: $row->mime_type,
            bytes: $bytes,
            sha256: $row->sha256,
            isOriginal: false,
        );
    }
}
