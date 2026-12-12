<?php

use App\Database\OwnerMigration;

/*
| Telling the officer when their request is decided (issue #368; Q142,
| Q143, Q144). Module M5, Lane 1.
|
| - messaging.staff_notice_items now also lists request_decided: a hold
|   request (#364) or a no-response request (#366) I asked was approved
|   or declined, on a case I can see, at the time it was decided, for 30
|   days. A lapsed request is not news. The item does not say why a
|   request was declined; the case's list of requests does.
| - The staff alerts count it as any new item; it is not kept past 30
|   days, so messaging.queue_staff_alerts_at is unchanged.
| - down() puts messaging.staff_notice_items back as 2026_12_10_012400
|   left it.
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

    private const TASKS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'task_assigned', c.id, c.reference, t.created_at, NULL
                FROM cases.tasks t
                JOIN cases.cases c ON c.id = t.case_id
                WHERE t.status = 'open' AND t.assignee_staff_id = access.current_staff_id()
                  AND t.created_by <> access.current_staff_id() AND cases.staff_can_see(c)
                UNION ALL
                SELECT 'task_due', c.id, c.reference, t.due_on::timestamp AT TIME ZONE 'Africa/Addis_Ababa', NULL
                FROM cases.tasks t
                JOIN cases.cases c ON c.id = t.case_id
                WHERE t.status = 'open' AND t.assignee_staff_id = access.current_staff_id()
                  AND t.due_on <= p_day AND cases.staff_can_see(c)
            SQL;

    private const HELPS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'help_waiting', NULL::uuid, NULL::text, q.asked_at, NULL
                FROM cases.help_inbox() q
                WHERE q.status = 'open'
                UNION ALL
                SELECT 'help_replied', c.id, c.reference, h.closed_at, NULL
                FROM cases.help_requests h
                JOIN cases.cases c ON c.id = h.case_id
                WHERE h.status IN ('answered', 'declined') AND cases.staff_can_see(c)
                  AND (h.asked_by = access.current_staff_id()
                    OR EXISTS (SELECT 1 FROM cases.assignments o
                      WHERE o.case_id = c.id AND o.ended_at IS NULL AND o.officer_id = access.current_staff_id()))
            SQL;

    // Waiting hold requests (#364): for a supervisor, or the queue handler on a senior-official case.
    private const HOLD_REQUESTS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'approval_waiting', c.id, c.reference, q.requested_at, NULL
                FROM cases.hold_requests q
                JOIN cases.cases c ON c.id = q.case_id
                WHERE q.decision IS NULL AND q.requested_by <> access.current_staff_id() AND cases.staff_can_see(c)
                  AND (sla.staff_acts_as(ARRAY['supervisor']) IS NOT NULL
                    OR (c.sensitivity = 'senior_official' AND sla.staff_acts_as(ARRAY['independent_queue_handler']) IS NOT NULL))
            SQL;

    // Waiting no-response requests (#366): as hold requests.
    private const NO_RESPONSE_REQUESTS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'approval_waiting', c.id, c.reference, q.requested_at, NULL
                FROM cases.no_response_requests q
                JOIN cases.cases c ON c.id = q.case_id
                WHERE q.decision IS NULL AND q.requested_by <> access.current_staff_id() AND cases.staff_can_see(c)
                  AND (sla.staff_acts_as(ARRAY['supervisor']) IS NOT NULL
                    OR (c.sensitivity = 'senior_official' AND sla.staff_acts_as(ARRAY['independent_queue_handler']) IS NOT NULL))
            SQL;

    // My hold and no-response requests, approved or declined (#368).
    private const REQUESTS_DECIDED = "\n".<<<'SQL'
                UNION ALL
                SELECT 'request_decided', c.id, c.reference, q.decided_at, NULL
                FROM cases.hold_requests q
                JOIN cases.cases c ON c.id = q.case_id
                WHERE q.decision IN ('approved', 'declined') AND q.requested_by = access.current_staff_id() AND cases.staff_can_see(c)
                UNION ALL
                SELECT 'request_decided', c.id, c.reference, q.decided_at, NULL
                FROM cases.no_response_requests q
                JOIN cases.cases c ON c.id = q.case_id
                WHERE q.decision IN ('approved', 'declined') AND q.requested_by = access.current_staff_id() AND cases.staff_can_see(c)
            SQL;

    public function up(): void
    {
        $this->asOwner();

        $this->run([
            self::noticeItems(self::TRANSLATIONS.self::HANDOVERS.self::REPORTS.self::TASKS.self::HELPS.self::HOLD_REQUESTS.self::NO_RESPONSE_REQUESTS.self::REQUESTS_DECIDED, self::STANDING_ITEMS.", 'task_due', 'help_waiting'"),
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            self::noticeItems(self::TRANSLATIONS.self::HANDOVERS.self::REPORTS.self::TASKS.self::HELPS.self::HOLD_REQUESTS.self::NO_RESPONSE_REQUESTS, self::STANDING_ITEMS.", 'task_due', 'help_waiting'"),
        ]);
    }

    /** messaging.staff_notice_items as in 2026_12_10_012400, with $extra after its last branch and $standing the kinds kept while they last. */
    private static function noticeItems(string $extra, string $standing): string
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
