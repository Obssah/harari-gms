<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\HoldReason;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * A case's hold requests, oldest first, for the C05 page and the C03
 * Approvals tab (issue #364; Q142): what was asked, by whom, and how it
 * was decided. A request is waiting while its decision is null; "lapsed"
 * means the case left investigation first. It runs in the staff RLS
 * context, so it lists only a case the person can see.
 */
final class ListHoldRequests
{
    /**
     * @return list<array{id: string, reason: HoldReason, public_reason: ?string, language: string, review_on: string, requested_by: string, requested_by_name: ?string, requested_at: string, decision: ?string, decided_by: ?string, decided_by_name: ?string, decided_at: ?string, decline_reason: ?string, hold_id: ?string}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?::uuid', [$caseId]) !== 1) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{id: string, reason_code: string, public_reason: ?string, language: string, review_on: string, requested_by: string, requested_by_name: ?string, requested_at: string, decision: ?string, decided_by: ?string, decided_by_name: ?string, decided_at: ?string, decline_reason: ?string, hold_id: ?string}> $rows */
            $rows = DB::select(
                'SELECT q.id, q.reason_code, q.public_reason, q.language, q.review_on::text AS review_on,
                        q.requested_by, rb.name AS requested_by_name, q.requested_at,
                        q.decision, q.decided_by, db.name AS decided_by_name, q.decided_at, q.decline_reason, q.hold_id
                 FROM cases.hold_requests q
                 LEFT JOIN access.staff_users rb ON rb.id = q.requested_by
                 LEFT JOIN access.staff_users db ON db.id = q.decided_by
                 WHERE q.case_id = ?::uuid
                 ORDER BY q.requested_at, q.id',
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'reason' => HoldReason::from($row->reason_code),
                'public_reason' => $row->public_reason,
                'language' => $row->language,
                'review_on' => $row->review_on,
                'requested_by' => $row->requested_by,
                'requested_by_name' => $row->requested_by_name,
                'requested_at' => $row->requested_at,
                'decision' => $row->decision,
                'decided_by' => $row->decided_by,
                'decided_by_name' => $row->decided_by_name,
                'decided_at' => $row->decided_at,
                'decline_reason' => $row->decline_reason,
                'hold_id' => $row->hold_id,
            ], $rows);
        });
    }
}
