<?php

namespace App\Actions\Cases;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The cases the signed-in person opened lately, for the Case workspace
 * entry (issue #1177): their own case.viewed events of the last DAYS days
 * (each opening of C05 writes one, #394), newest first, one row per case.
 * Read as gms_staff, so audit.events' policy and the cases' RLS apply: a
 * case the person can no longer see, or is now excluded from, drops out,
 * and so does a tombstoned case, which C05 no longer opens.
 * The index events_case_viewed_idx (actor, time) serves it.
 */
final class ListRecentCaseViews
{
    public const DAYS = 30;

    public const MAX_ROWS = 10;

    /**
     * @return list<array{id: string, reference: string, state: string, viewed_at: string}>
     */
    public function handle(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{id: string, reference: string, state: string, viewed_at: string}> $rows */
            $rows = DB::select(
                "SELECT c.id, c.reference, c.state, v.viewed_at
                 FROM (SELECT e.case_id, max(e.occurred_at) AS viewed_at
                       FROM audit.events e
                       WHERE e.action = 'case.viewed' AND e.actor_kind = 'staff'
                         AND e.actor_ref = access.current_staff_id()
                         AND e.occurred_at > now() - make_interval(days => ?)
                       GROUP BY e.case_id) v
                 JOIN cases.cases c ON c.id = v.case_id
                 WHERE c.tombstoned_at IS NULL
                 ORDER BY v.viewed_at DESC, c.reference
                 LIMIT ?",
                [self::DAYS, self::MAX_ROWS],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'reference' => $row->reference,
                'state' => $row->state,
                'viewed_at' => $row->viewed_at,
            ], $rows);
        });
    }
}
