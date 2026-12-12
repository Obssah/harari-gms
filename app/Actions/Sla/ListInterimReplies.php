<?php

namespace App\Actions\Sla;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The interim replies on a case, oldest first, each with the extension
 * that approved it, if any (screen C05, the SLA panel; sla-escalation.md
 * §3; issue #498). It runs in the staff RLS context, so a case the person
 * cannot see, or is excluded from, is not found. A reply of a tombstoned
 * case keeps its reason and dates, without its explanation. clock_running
 * tells whether the reply's resolution clock still runs: only a reply on a
 * running clock can still be approved.
 */
final class ListInterimReplies
{
    /**
     * @return list<array{id: string, clock_id: string, reason_code: string, explanation: ?string, explanation_language: ?string, new_due_date: string, sent_by: string, sent_by_name: string, sent_at: string, extension_seq: ?int, extension_days: ?int, approved_by_name: ?string, approver_level: ?string, approved_at: ?string, clock_running: bool}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        if (! Str::isUuid($caseId)) {
            throw new CaseNotFound('No such case.');
        }

        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT EXISTS (SELECT 1 FROM cases.cases WHERE id = ?::uuid)', [$caseId]) !== true) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{id: string, clock_id: string, reason_code: string, explanation: ?string, explanation_language: ?string, new_due_date: string, sent_by: string, sent_by_name: string, sent_at: string, extension_seq: ?int, extension_days: ?int, approved_by_name: ?string, approver_level: ?string, approved_at: ?string, clock_running: bool}> $rows */
            $rows = DB::select(
                'SELECT r.id, r.clock_id, r.reason_code, r.explanation, r.explanation_language, r.new_due_date::text AS new_due_date,
                        r.sent_by, s.name AS sent_by_name, r.sent_at,
                        e.seq AS extension_seq, e.days AS extension_days, a.name AS approved_by_name, e.approver_level, e.approved_at,
                        k.stopped_at IS NULL AS clock_running
                 FROM sla.interim_replies r
                 JOIN access.staff_users s ON s.id = r.sent_by
                 JOIN sla.case_clocks k ON k.id = r.clock_id
                 LEFT JOIN sla.extensions e ON e.interim_reply_id = r.id
                 LEFT JOIN access.staff_users a ON a.id = e.approved_by
                 WHERE r.case_id = ?::uuid
                 ORDER BY r.sent_at, e.seq NULLS LAST, r.id',
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'clock_id' => $row->clock_id,
                'reason_code' => $row->reason_code,
                'explanation' => $row->explanation,
                'explanation_language' => $row->explanation_language,
                'new_due_date' => $row->new_due_date,
                'sent_by' => $row->sent_by,
                'sent_by_name' => $row->sent_by_name,
                'sent_at' => $row->sent_at,
                'extension_seq' => $row->extension_seq,
                'extension_days' => $row->extension_days,
                'approved_by_name' => $row->approved_by_name,
                'approver_level' => $row->approver_level,
                'approved_at' => $row->approved_at,
                'clock_running' => $row->clock_running,
            ], $rows);
        });
    }
}
