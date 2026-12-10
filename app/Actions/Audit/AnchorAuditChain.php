<?php

namespace App\Actions\Audit;

use App\Audit\AnchorStatement;
use App\Audit\AuditChainBroken;
use App\Ports\KeyManager;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The daily anchor (data-model.md §8; issue #76), run by the worker.
 *
 * 1. audit.anchor_candidate() gives the head and verifies the chain since
 *    the last anchor. A broken chain is an incident: nothing is anchored.
 * 2. The statement is signed with the key manager's audit-anchor key.
 * 3. audit.record_anchor() checks the hash and the chain again, appends
 *    the anchor and an audit.anchored event.
 * 4. The signed statement is written to a file outside the database, in
 *    the directory the backups take (Lane 2), as
 *    anchor-<event id>.json with the public key beside it.
 *
 * The e-mailed or printed digest to the DPO comes with notifications.
 */
final class AnchorAuditChain
{
    private readonly string $exportDirectory;

    public function __construct(private readonly KeyManager $keys, ?string $exportDirectory = null)
    {
        $this->exportDirectory = $exportDirectory ?? storage_path('app/private/audit-anchors');
    }

    /**
     * @return string|null the export file, or null when nothing is new since the last anchor
     *
     * @throws AuditChainBroken
     */
    public function handle(): ?string
    {
        /** @var object{up_to_event_id: int, hash: ?string, previous_up_to: ?int, first_bad_id: ?int, problem: ?string} $candidate */
        $candidate = DB::selectOne(
            "SELECT up_to_event_id, encode(hash, 'hex') AS hash, previous_up_to, first_bad_id, problem FROM audit.anchor_candidate()",
        );

        if ($candidate->problem !== null) {
            throw new AuditChainBroken($candidate->first_bad_id, $candidate->problem);
        }

        if ($candidate->up_to_event_id === 0 || $candidate->up_to_event_id === $candidate->previous_up_to) {
            return null;
        }

        $publicKey = $this->keys->publicKey(AnchorStatement::KEY);
        $statement = new AnchorStatement(
            upToEventId: $candidate->up_to_event_id,
            hashHex: (string) $candidate->hash,
            previousUpTo: $candidate->previous_up_to,
            issuedAt: new DateTimeImmutable,
            keyFingerprint: AnchorStatement::fingerprint($publicKey),
        );
        $canonical = $statement->canonical();
        $signature = $this->keys->sign(AnchorStatement::KEY, $canonical);

        DB::transaction(fn () => DB::select(
            "SELECT audit.record_anchor(?, decode(?, 'hex'), ?, ?)",
            [$statement->upToEventId, $statement->hashHex, $canonical, $signature],
        ));

        return $this->export($statement->upToEventId, $canonical, $signature, $publicKey);
    }

    private function export(int $upTo, string $canonical, string $signature, string $publicKey): string
    {
        if (! is_dir($this->exportDirectory) && ! @mkdir($this->exportDirectory, 0700, true) && ! is_dir($this->exportDirectory)) {
            throw new RuntimeException('Cannot create the anchor export directory.');
        }

        $path = sprintf('%s/anchor-%012d.json', rtrim($this->exportDirectory, '/'), $upTo);
        $body = (string) json_encode(['statement' => $canonical, 'signature' => $signature, 'public_key' => $publicKey], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (file_put_contents($path, $body."\n", LOCK_EX) === false) {
            throw new RuntimeException('Cannot write the anchor export.');
        }

        return $path;
    }
}
