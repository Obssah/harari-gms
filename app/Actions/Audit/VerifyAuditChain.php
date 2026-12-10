<?php

namespace App\Actions\Audit;

use App\Audit\AnchorStatement;
use App\Audit\ChainStatus;
use App\Ports\KeyManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The nightly check (data-model.md §8), run by the worker:
 * - audit.verify() over the whole chain;
 * - every anchor still matches its event (audit.verify_anchors()), which
 *   catches a chain rewritten whole with recomputed hashes;
 * - every anchor's statement names its own event and hash and carries a
 *   valid audit-anchor signature, which catches anchors rewritten too by
 *   someone without the signing key.
 */
final class VerifyAuditChain
{
    public function __construct(private readonly KeyManager $keys) {}

    public function handle(): ChainStatus
    {
        /** @var object{checked: int, first_bad_id: ?int, problem: ?string} $chain */
        $chain = DB::selectOne('SELECT checked, first_bad_id, problem FROM audit.verify()');

        /** @var list<object{anchor_id: int, up_to_event_id: int, problem: string}> $mismatches */
        $mismatches = DB::select('SELECT anchor_id, up_to_event_id, problem FROM audit.verify_anchors()');
        $problems = array_map(
            fn (object $a): string => "anchor {$a->anchor_id} (event {$a->up_to_event_id}): {$a->problem}",
            $mismatches,
        );

        /** @var list<object{id: int, up_to_event_id: int, hash: string, statement: string, signature: string}> $anchors */
        $anchors = DB::select("SELECT id, up_to_event_id, encode(hash, 'hex') AS hash, statement, signature FROM audit.chain_anchors ORDER BY id");

        foreach ($anchors as $anchor) {
            $problem = $this->statementProblem($anchor);

            if ($problem !== null) {
                $problems[] = "anchor {$anchor->id} (event {$anchor->up_to_event_id}): {$problem}";
            }
        }

        return new ChainStatus((int) $chain->checked, $chain->first_bad_id, $chain->problem, count($anchors), $problems);
    }

    /**
     * @param  object{id: int, up_to_event_id: int, hash: string, statement: string, signature: string}  $anchor
     */
    private function statementProblem(object $anchor): ?string
    {
        if (! $this->keys->verify(AnchorStatement::KEY, $anchor->statement, $anchor->signature)) {
            return 'bad_signature';
        }

        try {
            $statement = AnchorStatement::parse($anchor->statement);
        } catch (InvalidArgumentException) {
            return 'bad_statement';
        }

        return $statement->upToEventId === $anchor->up_to_event_id && $statement->hashHex === $anchor->hash
            ? null
            : 'statement_mismatch';
    }
}
