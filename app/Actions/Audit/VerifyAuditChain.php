<?php

namespace App\Actions\Audit;

use App\Audit\AnchorStatement;
use App\Audit\ChainStatus;
use App\Ports\KeyManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * The nightly check (data-model.md §8), run by the worker, and kept in
 * audit.chain_checks for D17 (issue #244; Q90):
 * - audit.verify() over the whole chain;
 * - every anchor still matches its event (audit.verify_anchors()), which
 *   catches a chain rewritten whole with recomputed hashes;
 * - every anchor's statement names its own event and hash and carries a
 *   valid audit-anchor signature, which catches anchors rewritten too by
 *   someone without the signing key.
 *
 * The database runs the first two itself when it stores the check; this
 * class adds the third, which needs the anchor key.
 */
final class VerifyAuditChain
{
    /** The columns of a stored check, as stored() reads them. */
    public const CHECK_COLUMNS = 'id, events_checked, first_bad_id, problem, anchors, to_jsonb(anchor_problems)::text AS anchor_problems';

    public function __construct(private readonly KeyManager $keys) {}

    /**
     * @throws JsonException
     */
    public function handle(): ChainStatus
    {
        /** @var list<object{id: int, events_checked: int, first_bad_id: ?int, problem: ?string, anchors: int, anchor_problems: string}> $rows */
        $rows = DB::select(
            'SELECT '.self::CHECK_COLUMNS.' FROM audit.record_chain_check(ARRAY(SELECT jsonb_array_elements_text(?::jsonb)))',
            [json_encode($this->statementProblems(), JSON_THROW_ON_ERROR)],
        );

        return self::stored($rows[0]);
    }

    /**
     * The anchors whose signed statement does not hold, one line each.
     *
     * @return list<string>
     */
    public function statementProblems(): array
    {
        /** @var list<object{id: int, up_to_event_id: int, hash: string, statement: string, signature: string}> $anchors */
        $anchors = DB::select("SELECT id, up_to_event_id, encode(hash, 'hex') AS hash, statement, signature FROM audit.chain_anchors ORDER BY id");

        $problems = [];
        foreach ($anchors as $anchor) {
            $problem = $this->statementProblem($anchor);

            if ($problem !== null) {
                $problems[] = "anchor {$anchor->id} (event {$anchor->up_to_event_id}): {$problem}";
            }
        }

        return $problems;
    }

    /**
     * A row of audit.chain_checks, as CHECK_COLUMNS selects it.
     *
     * @param  object{id: int, events_checked: int, first_bad_id: ?int, problem: ?string, anchors: int, anchor_problems: string}  $row
     *
     * @throws JsonException
     */
    public static function stored(object $row): ChainStatus
    {
        $problems = json_decode($row->anchor_problems, true, 512, JSON_THROW_ON_ERROR);

        return new ChainStatus(
            checked: $row->events_checked,
            firstBadId: $row->first_bad_id,
            problem: $row->problem,
            anchors: $row->anchors,
            anchorProblems: is_array($problems) ? array_values(array_map(strval(...), $problems)) : [],
            checkId: $row->id,
        );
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
