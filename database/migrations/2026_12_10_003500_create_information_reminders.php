<?php

use App\Database\OwnerMigration;

/*
| Reminders for an open information request, and the rule for closing a
| case with no response (issue #150; sla-escalation.md §1, §7; domain-model.md
| T7, T20; notifications.md §4). Module M5, Lane 2.
|
| - messaging.send_information_reminders(), for gms_worker and run hourly,
|   sends the reminder on day 5 and day 10 of an open request: a generic
|   notice (event "reminder") to the citizen's chosen channels, counted on
|   the request and audited as information_request.reminded. At most two,
|   at least a day apart.
| - messaging.no_reply_due(case) says whether T20 may close the case: the
|   no-reply period of the case's SLA policy (14 days with a chosen notice
|   channel, 28 without) has passed since the request opened, not counting
|   declared shutdowns (sla.shutdown_time), and with a channel both
|   reminders have gone.
| - cases.staff_transition refuses T20 (close_no_response) until then.
|   Working assumption: "has a contact channel" means a channel chosen for
|   notices, until citizen accounts exist.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            // The time of declared shutdowns between two moments, overlaps counted once.
            <<<'SQL'
            CREATE FUNCTION sla.shutdown_time(p_from timestamptz, p_to timestamptz) RETURNS interval
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce(sum(upper(r) - lower(r)), interval '0')
              FROM unnest((
                SELECT range_agg(tstzrange(greatest(s.started_at, p_from), least(coalesce(s.ended_at, p_to), p_to)))
                FROM sla.shutdown_declarations s
                WHERE s.started_at < p_to AND coalesce(s.ended_at, p_to) > p_from
              )) r
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.shutdown_time(timestamptz, timestamptz) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION messaging.has_notice_channel(p_case uuid) RETURNS boolean
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (SELECT 1 FROM messaging.notice_preferences p WHERE p.case_id = p_case AND cardinality(p.channels) > 0)
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.has_notice_channel(uuid) FROM PUBLIC',

            // The case's no-reply period (A28), from its own policy version.
            <<<'SQL'
            CREATE FUNCTION messaging.no_reply_period(p_case cases.cases) RETURNS interval
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT make_interval(days => CASE WHEN messaging.has_notice_channel(p_case.id)
                THEN coalesce(v.no_reply_days_with_channel, 14)
                ELSE coalesce(v.no_reply_days_without_channel, 28) END)
              FROM (SELECT 1) x
              LEFT JOIN sla.sla_policy_versions v ON v.id = p_case.sla_policy_version_id
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.no_reply_period(cases.cases) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION messaging.no_reply_due(p_case_id uuid) RETURNS boolean
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              r messaging.information_requests;
              moment timestamptz := clock_timestamp();
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              SELECT * INTO r FROM messaging.information_requests q WHERE q.case_id = p_case_id AND q.ended_at IS NULL;
              IF r.id IS NULL THEN
                RETURN false;
              END IF;

              RETURN moment >= r.opened_at + messaging.no_reply_period(c) + sla.shutdown_time(r.opened_at, moment)
                AND (r.reminders_sent >= 2 OR NOT messaging.has_notice_channel(c.id));
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.no_reply_due(uuid) FROM PUBLIC',

            // Day 5 and day 10 of an open request, shutdown time not counted.
            <<<'SQL'
            CREATE FUNCTION messaging.send_information_reminders() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r record;
              moment timestamptz := clock_timestamp();
              sent integer := 0;
            BEGIN
              FOR r IN
                SELECT q.id, q.case_id, q.reminders_sent + 1 AS reminder
                FROM messaging.information_requests q
                WHERE q.ended_at IS NULL AND q.reminders_sent < 2
                  AND moment >= q.opened_at + CASE q.reminders_sent WHEN 0 THEN interval '5 days' ELSE interval '10 days' END
                    + sla.shutdown_time(q.opened_at, moment)
                  AND (q.last_reminder_at IS NULL OR moment >= q.last_reminder_at + interval '1 day')
                ORDER BY q.opened_at
                FOR UPDATE OF q SKIP LOCKED
              LOOP
                PERFORM messaging.queue_notice(r.case_id, 'reminder');
                UPDATE messaging.information_requests SET reminders_sent = r.reminder, last_reminder_at = moment WHERE id = r.id;
                PERFORM audit.append('system', NULL, NULL, 'information_request.reminded', r.case_id,
                  'messaging.information_requests:' || r.id::text, jsonb_build_object('reminder', r.reminder), NULL);
                sent := sent + 1;
              END LOOP;
              RETURN sent;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.send_information_reminders() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.send_information_reminders() TO gms_worker',

            // T20 waits for the period and the reminders.
            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.staff_transition(
                p_case_id uuid,
                p_action text,
                p_role text,
                p_reason_code text DEFAULT NULL,
                p_closure_reason text DEFAULT NULL,
                p_office_id uuid DEFAULT NULL,
                p_primary_case_id uuid DEFAULT NULL,
                p_source_ip inet DEFAULT NULL
            ) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF p_action = 'request_information' THEN
                RAISE EXCEPTION 'an information request needs its question: use messaging.request_information' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              -- T20 only after the no-reply period, and the reminders (issue #150).
              IF p_action = 'close_no_response' THEN
                PERFORM sla.visible_case(p_case_id);
                IF NOT messaging.no_reply_due(p_case_id) THEN
                  RAISE EXCEPTION 'the no-reply period has not passed, or the reminders have not gone' USING ERRCODE = '55000';
                END IF;
              END IF;

              RETURN cases.apply_transition(p_case_id, p_action, 'staff', access.current_staff_id(), p_role,
                p_reason_code, p_closure_reason, p_office_id, p_primary_case_id, p_source_ip);
            END
            $$
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.staff_transition(
                p_case_id uuid,
                p_action text,
                p_role text,
                p_reason_code text DEFAULT NULL,
                p_closure_reason text DEFAULT NULL,
                p_office_id uuid DEFAULT NULL,
                p_primary_case_id uuid DEFAULT NULL,
                p_source_ip inet DEFAULT NULL
            ) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF p_action = 'request_information' THEN
                RAISE EXCEPTION 'an information request needs its question: use messaging.request_information' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              RETURN cases.apply_transition(p_case_id, p_action, 'staff', access.current_staff_id(), p_role,
                p_reason_code, p_closure_reason, p_office_id, p_primary_case_id, p_source_ip);
            END
            $$
            SQL,
            'DROP FUNCTION messaging.send_information_reminders()',
            'DROP FUNCTION messaging.no_reply_due(uuid)',
            'DROP FUNCTION messaging.no_reply_period(cases.cases)',
            'DROP FUNCTION messaging.has_notice_channel(uuid)',
            'DROP FUNCTION sla.shutdown_time(timestamptz, timestamptz)',
        ]);
    }
};
