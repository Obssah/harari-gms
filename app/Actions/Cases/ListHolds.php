<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\HoldReason;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * A case's holds, newest first, for the C05 page (issue #524; T9; Q61):
 * why, the review date, the public reason the citizen reads, who placed
 * it and when, and how it ended. The open one has no end; a renewal ends
 * the hold it replaces with "renewed". It runs in the staff RLS context,
 * so it lists only a case the person can see.
 */
final class ListHolds
{
    /**
     * @return list<array{id: string, reason: HoldReason, review_on: string, public_reason: ?string, placed_by: string, placed_by_name: ?string, placed_at: string, ended_at: ?string, outcome: ?string}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $caseId) !== 1) {
            throw new CaseNotFound('No such case.');
        }

        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?::uuid', [$caseId]) !== 1) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{id: string, reason_code: string, review_on: string, public_reason: ?string, placed_by: string, placed_by_name: ?string, placed_at: string, ended_at: ?string, outcome: ?string}> $rows */
            $rows = DB::select(
                'SELECT h.id, h.reason_code, h.review_on::text AS review_on, m.body AS public_reason,
                        h.placed_by, u.name AS placed_by_name, h.placed_at, h.ended_at, h.outcome
                 FROM cases.holds h
                 LEFT JOIN messaging.messages m ON m.id = h.message_id
                 LEFT JOIN access.staff_users u ON u.id = h.placed_by
                 WHERE h.case_id = ?::uuid
                 ORDER BY h.placed_at DESC, h.id DESC',
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'reason' => HoldReason::from($row->reason_code),
                'review_on' => $row->review_on,
                'public_reason' => $row->public_reason,
                'placed_by' => $row->placed_by,
                'placed_by_name' => $row->placed_by_name,
                'placed_at' => $row->placed_at,
                'ended_at' => $row->ended_at,
                'outcome' => $row->outcome,
            ], $rows);
        });
    }
}
