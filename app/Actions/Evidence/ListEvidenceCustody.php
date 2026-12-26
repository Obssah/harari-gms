<?php

namespace App\Actions\Evidence;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The chain of custody of a case's evidence, for the Evidence tab of the
 * case workspace (screen C05d; issue #1181): each item's custody events,
 * oldest first: added, scanned, opened, downloaded, exported, shredded,
 * by whom, with the reason code when one was given. Read in the person's
 * RLS context: evidence.custody_events shows only the events of items
 * they may see (its staff_read policy), so a case they cannot open gives
 * none. No file name, no storage key.
 */
final class ListEvidenceCustody
{
    /**
     * @return array<string, list<array{event: string, actor_kind: string, actor_name: ?string, reason: ?string, occurred_at: string}>> evidence id => its events
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        /** @var list<object{evidence_id: string, event: string, actor_kind: string, actor_name: ?string, reason: ?string, occurred_at: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT k.evidence_id, k.event, k.actor_kind, s.name AS actor_name, k.reason, k.occurred_at
             FROM evidence.custody_events k
             JOIN evidence.evidence_items e ON e.id = k.evidence_id
             LEFT JOIN access.staff_users s ON s.id = k.actor_staff_id
             WHERE e.case_id = ?::uuid
             ORDER BY k.occurred_at, k.id',
            [$caseId],
        ));

        $custody = [];
        foreach ($rows as $row) {
            $custody[$row->evidence_id][] = [
                'event' => $row->event,
                'actor_kind' => $row->actor_kind,
                'actor_name' => $row->actor_name,
                'reason' => $row->reason,
                'occurred_at' => $row->occurred_at,
            ];
        }

        return $custody;
    }
}
