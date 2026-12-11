<?php

namespace App\Actions\Messaging;

use App\Domain\Messaging\StaffNoticeKind;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * The staff notification centre (notifications.md §6; issue #172; Q58):
 * the signed-in person's recent items, newest first, with the unread ones
 * marked. It runs in the staff RLS context, so a case the person cannot
 * see, or is excluded from, never appears.
 *
 * "A case I hold" is one whose open assignment I accepted (#164). Items
 * are kept for NOTICE_DAYS, except a hold review that is still due and an
 * approval still waiting.
 *
 * Approvals waiting (issue #182) are the Approvals tab's: a resolution
 * proposal with no decision, and an interim reply on a running resolution
 * clock with no extension yet, for supervisors and office heads, never
 * their own.
 */
final class ListStaffNotices
{
    public const NOTICE_DAYS = 30;

    public const MAX_ITEMS = 100;

    private const HELD = 'EXISTS (SELECT 1 FROM cases.assignments a
        WHERE a.case_id = c.id AND a.ended_at IS NULL AND a.officer_id = access.current_staff_id())';

    private const APPROVER = "sla.staff_acts_as(ARRAY['supervisor', 'office_head']) IS NOT NULL";

    /**
     * @param  DateTimeInterface|null  $today  the local date for hold reviews; today in Addis Ababa by default
     * @return array{seen_until: ?string, unread: int, items: list<array{kind: StaffNoticeKind, case_id: string, reference: string, at: string, level: ?int, unread: bool}>}
     */
    public function handle(StaffUser $user, ?DateTimeInterface $today = null): array
    {
        $day = ($today ?? CarbonImmutable::now('Africa/Addis_Ababa'))->format('Y-m-d');

        return StaffContext::run($user->id, function () use ($day): array {
            /** @var ?string $seenUntil */
            $seenUntil = DB::scalar('SELECT seen_until FROM access.staff_notice_reads WHERE staff_user_id = access.current_staff_id()');

            /** @var list<object{kind: string, case_id: string, reference: string, at: string, level: ?int, unread: bool}> $rows */
            $rows = DB::select(
                "SELECT n.kind, n.case_id, n.reference, n.at, n.level,
                        n.at > coalesce((SELECT r.seen_until FROM access.staff_notice_reads r
                                         WHERE r.staff_user_id = access.current_staff_id()), '-infinity') AS unread
                 FROM (
                   SELECT 'escalation' AS kind, c.id AS case_id, c.reference, e.occurred_at AS at, a.at_level AS level
                   FROM sla.escalation_alerts a
                   JOIN sla.escalation_events e ON e.id = a.event_id
                   JOIN cases.cases c ON c.id = e.case_id
                   WHERE a.staff_id = access.current_staff_id()
                   UNION ALL
                   SELECT 'assignment', c.id, c.reference, x.assigned_at, NULL
                   FROM cases.assignments x
                   JOIN cases.cases c ON c.id = x.case_id
                   WHERE x.ended_at IS NULL AND x.officer_id IS NULL
                     AND EXISTS (SELECT 1 FROM access.role_assignments r
                       WHERE r.staff_user_id = access.current_staff_id() AND r.role = 'case_officer'
                         AND r.scope_id = x.office_id
                         AND now() <@ tstzrange(r.valid_from, r.valid_to))
                   UNION ALL
                   SELECT 'information_answered', c.id, c.reference, q.ended_at, NULL
                   FROM messaging.information_requests q
                   JOIN cases.cases c ON c.id = q.case_id
                   WHERE q.outcome = 'answered' AND (q.requested_by = access.current_staff_id() OR ".self::HELD.")
                   UNION ALL
                   SELECT 'hold_review_due', c.id, c.reference, h.review_on::timestamp AT TIME ZONE 'Africa/Addis_Ababa', NULL
                   FROM cases.holds h
                   JOIN cases.cases c ON c.id = h.case_id
                   WHERE h.ended_at IS NULL AND h.review_on <= ?::date
                     AND (h.placed_by = access.current_staff_id() OR ".self::HELD.")
                   UNION ALL
                   SELECT 'approval_waiting', c.id, c.reference, p.proposed_at, NULL
                   FROM cases.resolution_proposals p
                   JOIN cases.cases c ON c.id = p.case_id
                   WHERE p.decision IS NULL AND p.proposed_by <> access.current_staff_id() AND ".self::APPROVER."
                   UNION ALL
                   SELECT 'approval_waiting', c.id, c.reference, r.sent_at, NULL
                   FROM sla.interim_replies r
                   JOIN sla.case_clocks k ON k.id = r.clock_id
                   JOIN cases.cases c ON c.id = r.case_id
                   WHERE k.stopped_at IS NULL AND r.sent_by <> access.current_staff_id()
                     AND NOT EXISTS (SELECT 1 FROM sla.extensions x WHERE x.interim_reply_id = r.id)
                     AND ".self::APPROVER.'
                 ) n
                 WHERE n.kind IN (?, ?) OR n.at >= now() - make_interval(days => ?)
                 ORDER BY n.at DESC, n.kind, n.case_id
                 LIMIT ?',
                [$day, StaffNoticeKind::HoldReviewDue->value, StaffNoticeKind::ApprovalWaiting->value, self::NOTICE_DAYS, self::MAX_ITEMS],
            );

            $items = array_map(fn (object $row): array => [
                'kind' => StaffNoticeKind::from($row->kind),
                'case_id' => $row->case_id,
                'reference' => $row->reference,
                'at' => $row->at,
                'level' => $row->level,
                'unread' => $row->unread,
            ], $rows);

            return [
                'seen_until' => $seenUntil,
                'unread' => count(array_filter($items, fn (array $item): bool => $item['unread'])),
                'items' => $items,
            ];
        });
    }
}
