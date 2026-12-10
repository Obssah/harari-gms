<?php

namespace App\Actions\Audit;

use App\Audit\AnchorStatement;
use App\Ports\KeyManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * Checks an exported anchor file (data-model.md §8) against its signature
 * and the database. The public key in the file is not trusted: it must be
 * the key manager's own audit-anchor key.
 *
 * Returns the problems found; none means the export, the anchor row and
 * the event still agree.
 */
final class CheckAnchorExport
{
    public function __construct(private readonly KeyManager $keys) {}

    /**
     * @return list<string>
     */
    public function handle(string $exportJson): array
    {
        try {
            $file = json_decode($exportJson, true, 3, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ['not_an_export'];
        }

        if (! is_array($file) || ! is_string($file['statement'] ?? null) || ! is_string($file['signature'] ?? null) || ! is_string($file['public_key'] ?? null)) {
            return ['not_an_export'];
        }

        $problems = [];

        if (! hash_equals($this->keys->publicKey(AnchorStatement::KEY), $file['public_key'])) {
            $problems[] = 'unknown_key';
        }

        if (! $this->keys->verify(AnchorStatement::KEY, $file['statement'], $file['signature'])) {
            $problems[] = 'bad_signature';
        }

        try {
            $statement = AnchorStatement::parse($file['statement']);
        } catch (InvalidArgumentException) {
            return [...$problems, 'bad_statement'];
        }

        /** @var object{hash: string, statement: string, event_hash: ?string}|null $row */
        $row = DB::selectOne(
            "SELECT encode(hash, 'hex') AS hash, statement, encode(event_hash, 'hex') AS event_hash FROM audit.anchor(?)",
            [$statement->upToEventId],
        );

        return match (true) {
            $row === null => [...$problems, 'anchor_missing'],
            $row->statement !== $file['statement'] || $row->hash !== $statement->hashHex => [...$problems, 'anchor_differs'],
            $row->event_hash !== $statement->hashHex => [...$problems, 'event_differs'],
            default => $problems,
        };
    }
}
