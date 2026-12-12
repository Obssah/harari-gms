<?php

use App\Database\OwnerMigration;

/*
| Help from another office in the staff notification centre (FM-042 part
| b; issue #346; screen-index.md C05; Q132, Q133). Module M5, Lane 1.
|
| - messaging.staff_notice_items now also lists:
|     help_waiting: an open request to an office the person handles cases
|       in (cases.help_inbox), at the time it was asked. Like the inbox it
|       carries no case and no reference, and it stays while the request
|       is open, like a waiting approval.
|     help_replied: a request on a case the person can see was answered
|       or declined, for whoever asked it and whoever holds the case now,
|       at the time it was closed, for 30 days. A withdrawn request is
|       not news to anyone.
|   No item says what was asked or answered.
| - messaging.queue_staff_alerts_at: a daily digest counts each open
|   request waiting, even once seen; an immediate alert counts a new
|   request or reply once. The alert texts stay content-free (Q68).
| - down() puts both functions back as 2026_12_10_011200 left them.
*/

return new class extends OwnerMigration
{
    private const STANDING_ITEMS = "'hold_review_due', 'approval_waiting', 'translation_waiting'";

    private const STANDING_ALERTS = "'assignment', 'hold_review_due', 'approval_waiting', 'translation_waiting'";

    private const COUNT = 'count(DISTINCT n.case_id) + count(*) FILTER (WHERE n.case_id IS NULL)';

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

    public function up(): void
    {
        $this->asOwner();

        $this->run([
            self::noticeItems(self::TRANSLATIONS.self::HANDOVERS.self::REPORTS.self::TASKS.self::HELPS, self::STANDING_ITEMS.", 'task_due', 'help_waiting'"),
            self::queueAlerts(self::COUNT, self::STANDING_ALERTS.", 'task_due', 'help_waiting'"),
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            self::queueAlerts(self::COUNT, self::STANDING_ALERTS.", 'task_due'"),
            self::noticeItems(self::TRANSLATIONS.self::HANDOVERS.self::REPORTS.self::TASKS, self::STANDING_ITEMS.", 'task_due'"),
        ]);
    }

    /** messaging.staff_notice_items as in 2026_12_10_010200, with $extra after its last branch and $standing the kinds kept while they last. */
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

    /** messaging.queue_staff_alerts_at as in 2026_12_10_006100, with $count the number of cases and $standing the kinds a digest counts while they last. */
    private static function queueAlerts(string $count, string $standing): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION messaging.queue_staff_alerts_at(p_at timestamptz)
            RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              local_at timestamp := p_at AT TIME ZONE 'Africa/Addis_Ababa';
              today date := (p_at AT TIME ZONE 'Africa/Addis_Ababa')::date;
              before text := current_setting('app.staff_id', true);
              ch record;
              seen timestamptz;
              since timestamptz;
              cases integer;
              newest timestamptz;
              queued integer := 0;
            BEGIN
              IF p_at IS NULL THEN
                RAISE EXCEPTION 'give the time to queue for' USING ERRCODE = '22023';
              END IF;
              PERFORM pg_advisory_xact_lock(hashtext('messaging.queue_staff_alerts'));

              FOR ch IN
                SELECT a.staff_user_id, a.channel, a.cadence, a.locale
                FROM access.staff_alert_choices a
                JOIN access.staff_users u ON u.id = a.staff_user_id
                WHERE u.status = 'active'
                ORDER BY a.staff_user_id
              LOOP
                CONTINUE WHEN ch.channel = 'sms' AND (local_at::time >= time '21:00' OR local_at::time < time '07:00');

                SELECT r.seen_until INTO seen FROM access.staff_notice_reads r WHERE r.staff_user_id = ch.staff_user_id;
                seen := coalesce(seen, '-infinity');

                IF ch.cadence = 'daily' THEN
                  CONTINUE WHEN local_at::time < time '07:00';
                  CONTINUE WHEN EXISTS (
                    SELECT 1 FROM messaging.staff_alerts s
                    WHERE s.staff_user_id = ch.staff_user_id AND s.cadence = 'daily'
                      AND (s.queued_at AT TIME ZONE 'Africa/Addis_Ababa')::date = today);

                  PERFORM set_config('app.staff_id', ch.staff_user_id::text, true);
                  SELECT {$count}, max(n.at) INTO cases, newest
                  FROM messaging.staff_notice_items(today) n
                  WHERE n.at > seen OR n.kind IN ({$standing});
                ELSE
                  CONTINUE WHEN EXISTS (
                    SELECT 1 FROM messaging.staff_alerts s
                    WHERE s.staff_user_id = ch.staff_user_id AND s.cadence = 'immediate'
                      AND s.queued_at > p_at - interval '1 hour');

                  SELECT max(s.newest_item_at) INTO since
                  FROM messaging.staff_alerts s
                  WHERE s.staff_user_id = ch.staff_user_id AND s.cadence = 'immediate';

                  PERFORM set_config('app.staff_id', ch.staff_user_id::text, true);
                  SELECT {$count}, max(n.at) INTO cases, newest
                  FROM messaging.staff_notice_items(today) n
                  WHERE n.at > greatest(seen, coalesce(since, '-infinity'));
                  CONTINUE WHEN cases = 0;
                END IF;

                INSERT INTO messaging.staff_alerts (staff_user_id, cadence, channel, locale, case_count, newest_item_at, status, queued_at)
                VALUES (ch.staff_user_id, ch.cadence, ch.channel, ch.locale, cases, newest,
                        CASE WHEN cases = 0 THEN 'empty' ELSE 'queued' END, p_at);
                IF cases > 0 THEN
                  queued := queued + 1;
                END IF;
              END LOOP;

              PERFORM set_config('app.staff_id', coalesce(before, ''), true);
              RETURN queued;
            END
            \$\$
            SQL;
    }
};
