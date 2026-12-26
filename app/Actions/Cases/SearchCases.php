<?php

namespace App\Actions\Cases;

use App\Domain\Cases\SearchTimedOut;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The staff search page (C04; issue #242; ADR-0005; Q89): a case by its
 * reference, or the cases whose description holds the words typed, a
 * part of a word or a near spelling, the best first. Amharic text is
 * compared with its homophone letters folded; Harari is not (Q19). It
 * runs in the staff RLS context, so it finds only cases the person sees:
 * an excluded person gets no hit and no count. It returns no case text.
 * Each hit names its lead office, for the C04 page (issue #456), in the
 * function's own order. It narrows to a state, a lead office and the days
 * the case was filed, Addis Ababa days, both included (issue #1209).
 *
 * A search has its own statement timeout, shorter than the one gms_staff
 * has for every statement (database/sql/roles.sql), set for its
 * transaction only (threat model §8; issue #739; Q204). A search the
 * database cancels is SearchTimedOut.
 */
final class SearchCases
{
    public const MAX_RESULTS = 100;

    /**
     * @param  ?string  $filedFrom  the first filing day (Y-m-d), or none
     * @param  ?string  $filedTo  the last filing day (Y-m-d), included, or none
     * @return list<array{id: string, reference: string, state: string, lead_office_id: ?string, lead_office_name: ?string, created_at: string, matched: string, rank: float}>
     *
     * @throws InvalidArgumentException
     * @throws SearchTimedOut
     */
    public function handle(StaffUser $user, string $query, ?string $state = null, ?string $officeId = null, int $limit = 25, ?string $filedFrom = null, ?string $filedTo = null): array
    {
        try {
            /** @var list<object{id: string, reference: string, state: string, lead_office_id: ?string, lead_office_name: ?string, created_at: string, matched: string, rank: float}> $rows */
            $rows = StaffContext::run($user->id, function () use ($query, $state, $officeId, $limit, $filedFrom, $filedTo): array {
                DB::select("SELECT set_config('statement_timeout', ?, true)", [self::timeoutMs().'ms']);

                return DB::select(
                    'SELECT f.id, f.reference, f.state, f.lead_office_id, o.name AS lead_office_name, f.created_at, f.matched, f.rank
                 FROM cases.search_cases(?, ?, ?::uuid, ?::integer, ?::date, ?::date)
                   WITH ORDINALITY AS f (id, reference, state, lead_office_id, created_at, matched, rank, n)
                 LEFT JOIN directory.offices o ON o.id = f.lead_office_id
                 ORDER BY f.n',
                    [$query, $state, $officeId, $limit, $filedFrom, $filedTo],
                );
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '22023') {
                throw new InvalidArgumentException('A search is 2 to 200 characters, returns 1 to 100 cases, and its first filing day is not after the last.', previous: $e);
            }
            if ($e->getCode() === '57014') {
                throw new SearchTimedOut('The search ran past its time limit.', previous: $e);
            }

            throw $e;
        }

        return array_map(fn (object $row): array => [
            'id' => $row->id,
            'reference' => $row->reference,
            'state' => $row->state,
            'lead_office_id' => $row->lead_office_id,
            'lead_office_name' => $row->lead_office_name,
            'created_at' => $row->created_at,
            'matched' => $row->matched,
            'rank' => (float) $row->rank,
        ], $rows);
    }

    /** The search's own statement timeout, in milliseconds: at least 100. */
    public static function timeoutMs(): int
    {
        return max(100, (int) config('gms.search.timeout_ms'));
    }
}
