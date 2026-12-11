<?php

use App\Database\OwnerMigration;

/*
| Unseal requests waiting in the staff notification centre (issue #210;
| notifications.md §6; domain-model.md §4.2; Q73). Module M5, Lane 2.
|
| - messaging.staff_notice_items now also lists, as approval_waiting, each
|   pending unseal request that the person may still decide: they can see
|   the case, hold a role (supervisor or DPO) whose decision on it is still
|   missing, did not make the request and have not decided it. As other
|   approvals, it shows for as long as it waits. It carries the case and
|   the time of the request only: no reason, legal basis or name.
| - So the staff alert queue counts it with the other approvals waiting,
|   and leaves out a case the person is excluded from.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            self::noticeItems("\n".<<<'SQL'
                UNION ALL
                SELECT 'approval_waiting', c.id, c.reference, u.created_at, NULL
                FROM identity.unseal_requests u
                JOIN cases.cases c ON c.id = u.case_id
                WHERE u.status = 'pending' AND u.requested_by <> access.current_staff_id() AND cases.staff_can_see(c)
                  AND NOT EXISTS (SELECT 1 FROM identity.unseal_approvals d
                    WHERE d.request_id = u.id AND d.approver_staff_id = access.current_staff_id())
                  AND EXISTS (SELECT 1 FROM unnest(ARRAY['supervisor', 'dpo']) AS r (role)
                    WHERE sla.staff_acts_as(ARRAY[r.role]) IS NOT NULL
                      AND NOT EXISTS (SELECT 1 FROM identity.unseal_approvals d
                        WHERE d.request_id = u.id AND d.role = r.role))
            SQL),
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            self::noticeItems(''),
        ]);
    }

    /** messaging.staff_notice_items as in 2026_12_10_005500, with $extra (from a new line) after its last branch. */
    private static function noticeItems(string $extra): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION messaging.staff_notice_items(p_day date)
            RETURNS TABLE (kind text, case_id uuid, reference text, at timestamptz, level smallint)
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS \$\$
              SELECT n.kind, n.case_id, n.reference, n.at, n.level
              FROM (
                SELECT 'escalation' AS kind, c.id AS case_id, c.reference, e.occurred_at AS at, a.at_level AS level
                FROM sla.escalation_alerts a
                JOIN sla.escalation_events e ON e.id = a.event_id
                JOIN cases.cases c ON c.id = e.case_id
                WHERE a.staff_id = access.current_staff_id() AND cases.staff_can_see(c)
                UNION ALL
                SELECT 'assignment', c.id, c.reference, x.assigned_at, NULL
                FROM cases.assignments x
                JOIN cases.cases c ON c.id = x.case_id
                WHERE x.ended_at IS NULL AND x.officer_id IS NULL AND cases.staff_can_see(c)
                  AND EXISTS (SELECT 1 FROM access.role_assignments r
                    WHERE r.staff_user_id = access.current_staff_id() AND r.role = 'case_officer'
                      AND r.scope_id = x.office_id
                      AND now() <@ tstzrange(r.valid_from, r.valid_to))
                UNION ALL
                SELECT 'information_answered', c.id, c.reference, q.ended_at, NULL
                FROM messaging.information_requests q
                JOIN cases.cases c ON c.id = q.case_id
                WHERE q.outcome = 'answered' AND cases.staff_can_see(c)
                  AND (q.requested_by = access.current_staff_id()
                    OR EXISTS (SELECT 1 FROM cases.assignments h
                      WHERE h.case_id = c.id AND h.ended_at IS NULL AND h.officer_id = access.current_staff_id()))
                UNION ALL
                SELECT 'hold_review_due', c.id, c.reference, h.review_on::timestamp AT TIME ZONE 'Africa/Addis_Ababa', NULL
                FROM cases.holds h
                JOIN cases.cases c ON c.id = h.case_id
                WHERE h.ended_at IS NULL AND h.review_on <= p_day AND cases.staff_can_see(c)
                  AND (h.placed_by = access.current_staff_id()
                    OR EXISTS (SELECT 1 FROM cases.assignments o
                      WHERE o.case_id = c.id AND o.ended_at IS NULL AND o.officer_id = access.current_staff_id()))
                UNION ALL
                SELECT 'approval_waiting', c.id, c.reference, p.proposed_at, NULL
                FROM cases.resolution_proposals p
                JOIN cases.cases c ON c.id = p.case_id
                WHERE p.decision IS NULL AND p.proposed_by <> access.current_staff_id() AND cases.staff_can_see(c)
                  AND sla.staff_acts_as(ARRAY['supervisor', 'office_head']) IS NOT NULL
                UNION ALL
                SELECT 'approval_waiting', c.id, c.reference, r.sent_at, NULL
                FROM sla.interim_replies r
                JOIN sla.case_clocks k ON k.id = r.clock_id
                JOIN cases.cases c ON c.id = r.case_id
                WHERE k.stopped_at IS NULL AND r.sent_by <> access.current_staff_id() AND cases.staff_can_see(c)
                  AND NOT EXISTS (SELECT 1 FROM sla.extensions x WHERE x.interim_reply_id = r.id)
                  AND sla.staff_acts_as(ARRAY['supervisor', 'office_head']) IS NOT NULL{$extra}
              ) n
              -- Items show for 30 days; a due hold review and a waiting approval for as long as they last.
              WHERE n.kind IN ('hold_review_due', 'approval_waiting') OR n.at >= now() - interval '30 days'
            \$\$
            SQL;
    }
};
