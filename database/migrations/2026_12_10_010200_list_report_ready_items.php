<?php

use App\Database\OwnerMigration;

/*
| A monthly report ready, in the staff notification centre (issue #317;
| notifications.md §6; staff-console-map.md C19; Q117, Q118, Q119).
| Module M5, Lane 1.
|
| - messaging.staff_notice_items now also lists report_ready: each built
|   run in analytics.my_reports(), so for the owner and for each
|   recipient who can read the report now, at the time it was built.
|   Like a translation waiting (Q74), it has no case and no reference.
|   It shows for 30 days, like the other dated items. A skipped run is
|   not an item.
| - The external staff alerts (messaging.queue_staff_alerts_at) read the
|   same feed and count an item with no case as one, so they need no
|   change.
| - down() puts the function back, byte for byte.
*/

return new class extends OwnerMigration
{
    private const STANDING_ITEMS = "'hold_review_due', 'approval_waiting', 'translation_waiting'";

    private const TRANSLATIONS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'translation_waiting', NULL::uuid, NULL::text, q.requested_at, NULL
                FROM cases.translation_queue() q
            SQL;

    private const HANDOVERS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'case_handed_over', c.id, c.reference, h.handed_at, NULL
                FROM cases.officer_handovers h
                JOIN cases.assignments x ON x.id = h.to_assignment_id
                JOIN cases.cases c ON c.id = h.case_id
                WHERE x.ended_at IS NULL AND x.officer_id = access.current_staff_id() AND cases.staff_can_see(c)
            SQL;

    private const REPORTS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'report_ready', NULL::uuid, NULL::text, r.built_at, NULL
                FROM analytics.my_reports() r
                WHERE r.status = 'built'
            SQL;

    public function up(): void
    {
        $this->asOwner();

        $this->run([self::noticeItems(self::TRANSLATIONS.self::HANDOVERS.self::REPORTS)]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([self::noticeItems(self::TRANSLATIONS.self::HANDOVERS)]);
    }

    /** messaging.staff_notice_items as in 2026_12_10_007200, with $extra after its last branch. */
    private static function noticeItems(string $extra): string
    {
        $standing = self::STANDING_ITEMS;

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
                  AND sla.staff_acts_as(ARRAY['supervisor', 'office_head']) IS NOT NULL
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
                        WHERE d.request_id = u.id AND d.role = r.role)){$extra}
              ) n
              -- Items show for 30 days; a due hold review and a waiting approval for as long as they last.
              WHERE n.kind IN ({$standing}) OR n.at >= now() - interval '30 days'
            \$\$
            SQL;
    }
};
