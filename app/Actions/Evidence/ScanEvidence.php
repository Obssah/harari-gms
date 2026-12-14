<?php

namespace App\Actions\Evidence;

use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Evidence\EvidenceMissing;
use App\Domain\Evidence\EvidenceNotFound;
use App\Domain\Evidence\EvidenceNotReady;
use App\Domain\Evidence\EvidenceTampered;
use App\Domain\Evidence\SafeCopy;
use App\Domain\Evidence\ScannerUnavailable;
use App\Domain\Evidence\ScanVerdict;
use App\Domain\Evidence\StorageArea;
use App\Ports\EvidenceStore;
use App\Ports\MalwareScanner;
use App\Ports\MetadataStripper;
use App\Support\Crypto\ObjectCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The worker scans one pending item (ADR-0011 steps 3, 4 and 6; issue
 * #72). Runs as gms_worker, in the network-isolated worker.
 *
 * 1. evidence.scan_input gives the object key and the wrapped data key.
 * 2. The object is decrypted and checked against the upload SHA-256. An
 *    object that does not decrypt or does not match is quarantined, with
 *    a GMS.Integrity finding: it is not what the filer sent.
 * 3. The scanner gives its verdict. No verdict (ScannerUnavailable): the
 *    item stays pending, and the scan is retried.
 * 4. A clean image, DOCX, XLSX or PDF gets a safe copy without metadata
 *    (TM-6.2), and a clean sound file a cleaned Ogg/Opus copy (ADR-0038),
 *    encrypted under its own data key and stored in the evidence area.
 *    A voice note that gets no sound copy, or whose copy plays for more
 *    than 5 minutes, is refused (quarantined) with a finding, like a file
 *    that does not match its hash (ADR-0038 point 4; Q283; issue #968).
 * 5. evidence.record_scan records it all, with custody and audit events,
 *    and a clean original moves out of quarantine. If recording fails, the
 *    safe copy is deleted again; the move is safe to retry.
 *
 * The alert to staff on an infected file comes with notifications.
 */
final class ScanEvidence
{
    public const FINDING_UNDECRYPTABLE = 'GMS.Integrity.Undecryptable';

    public const FINDING_HASH_MISMATCH = 'GMS.Integrity.HashMismatch';

    public const FINDING_VOICE_NOT_AUDIO = 'GMS.VoiceNote.NotAudio';

    public const FINDING_VOICE_TOO_LONG = 'GMS.VoiceNote.TooLong';

    public function __construct(
        private readonly EvidenceStore $store,
        private readonly ObjectCipher $objects,
        private readonly MalwareScanner $scanner,
        private readonly MetadataStripper $stripper,
    ) {}

    /**
     * @throws EvidenceNotFound|EvidenceNotReady|EvidenceMissing|ScannerUnavailable
     */
    public function handle(string $evidenceId): ScanVerdict
    {
        /** @var object{object_key: string, wrapped_dek: string, mime_type: string, sha256: string, kind: string} $input */
        $input = $this->query(fn (): object => DB::transaction(fn (): object => DB::selectOne(
            "SELECT object_key, wrapped_dek, mime_type, encode(sha256, 'hex') AS sha256, kind FROM evidence.scan_input(?::uuid)",
            [$evidenceId],
        )));

        $bytes = null;

        try {
            $bytes = $this->objects->decrypt($this->store->get(StorageArea::Quarantine, $input->object_key), $input->wrapped_dek, $input->object_key);
            $verdict = hash_equals($input->sha256, hash('sha256', $bytes))
                ? $this->scanner->scan($bytes)
                : ScanVerdict::infected(self::FINDING_HASH_MISMATCH);
        } catch (EvidenceTampered) {
            $verdict = ScanVerdict::infected(self::FINDING_UNDECRYPTABLE);
        }

        $safe = $verdict->clean && $bytes !== null ? $this->stripper->safeCopy($bytes, $input->mime_type) : null;

        if ($verdict->clean && $input->kind === EvidenceKind::VoiceNote->value) {
            $refusal = self::voiceNoteRefusal($safe);
            if ($refusal !== null) {
                $verdict = ScanVerdict::infected($refusal);
                $safe = null;
            }
        }

        $sealed = $safe !== null ? $this->storeSafeCopy($safe) : null;

        try {
            $this->query(fn () => DB::transaction(function () use ($evidenceId, $verdict, $safe, $sealed, $input): void {
                DB::select(
                    "SELECT evidence.record_scan(?::uuid, ?::boolean, ?, ?, ?, ?::bigint, decode(?, 'hex'), ?)",
                    [$evidenceId, $verdict->clean ? 'true' : 'false', $verdict->finding,
                        $sealed['key'] ?? null, $safe?->mimeType, $safe !== null ? strlen($safe->bytes) : null,
                        $safe !== null ? hash('sha256', $safe->bytes) : null, $sealed['wrapped_dek'] ?? null],
                );

                if ($verdict->clean) {
                    $this->store->move(StorageArea::Quarantine, StorageArea::Evidence, $input->object_key);
                }
            }));
        } catch (Throwable $e) {
            if ($sealed !== null) {
                $this->store->delete(StorageArea::Evidence, $sealed['key']);
            }

            throw $e;
        }

        return $verdict;
    }

    /** Why a clean voice note is refused, or null when its cleaned copy is sound of at most 5 minutes. */
    private static function voiceNoteRefusal(?SafeCopy $safe): ?string
    {
        return match (true) {
            $safe === null || $safe->seconds === null || $safe->mimeType !== 'audio/ogg' => self::FINDING_VOICE_NOT_AUDIO,
            $safe->seconds > EvidenceLimits::MAX_VOICE_NOTE_SECONDS => self::FINDING_VOICE_TOO_LONG,
            default => null,
        };
    }

    /**
     * @return array{key: string, wrapped_dek: string}
     */
    private function storeSafeCopy(SafeCopy $safe): array
    {
        $key = bin2hex(random_bytes(32));
        $sealed = $this->objects->encrypt($safe->bytes, $key);
        $this->store->put(StorageArea::Evidence, $key, $sealed['ciphertext']);

        return ['key' => $key, 'wrapped_dek' => $sealed['wrapped_dek']];
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $call
     * @return T
     */
    private function query(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'P0002' => new EvidenceNotFound('No such evidence.', previous: $e),
                '55000' => new EvidenceNotReady('This item was already scanned.', previous: $e),
                default => $e,
            };
        }
    }
}
