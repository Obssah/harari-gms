<?php

use App\Database\OwnerMigration;

/*
| On hold, with its review date (issue #154; domain-model.md S6, T9, T10;
| sla-escalation.md §1 "On-hold review", §5.1 L1 row). Module M3/M5, Lane 2.
|
| - cases.holds: one per T9, at most one open per case. The reason code
|   is one of the two the domain model names; the public reason is a
|   staff message in the case thread, so the citizen reads it there and
|   it is cleared at the tombstone with the rest of the thread.
| - T9 goes only through cases.put_on_hold (a supervisor or the queue
|   handler, as the transition rules say), with a review date after today
|   and at most 30 days ahead. cases.staff_transition refuses put_on_hold.
| - Leaving on_hold ends the hold: "resumed" back to investigation (T10),
|   "case_closed" otherwise.
| - sla.wanted_escalation (as replaced in 003600): an open hold whose
|   review date is passed by 3 working days wants L1, trigger
|   on_hold_review, reason hold_review_overdue. It is not a breach: once
|   the hold ends, the case returns to L0.
| - Rolling back fails while hold_review_overdue events exist, as events
|   are never changed or removed.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.holds (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                reason_code text NOT NULL CHECK (reason_code IN ('court_case', 'statutory_process')),
                message_id uuid NOT NULL UNIQUE REFERENCES messaging.messages (id),
                review_on date NOT NULL,
                placed_by uuid NOT NULL REFERENCES access.staff_users (id),
                placed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                ended_at timestamptz,
                outcome text CHECK (outcome IN ('resumed', 'case_closed')),
                CONSTRAINT holds_ended CHECK ((ended_at IS NULL) = (outcome IS NULL)),
                CONSTRAINT holds_ended_after CHECK (ended_at IS NULL OR ended_at >= placed_at),
                CONSTRAINT holds_review_within_30_days CHECK (review_on <= (placed_at AT TIME ZONE 'Africa/Addis_Ababa')::date + 30)
            )
            SQL,
            "COMMENT ON TABLE cases.holds IS 'One per T9 (domain-model.md S6). The public reason is message_id, in the case thread. Ends once, when the case leaves on_hold.'",
            'CREATE INDEX holds_case_idx ON cases.holds (case_id)',
            'CREATE UNIQUE INDEX holds_one_open ON cases.holds (case_id) WHERE ended_at IS NULL',

            // Never deleted; changed only to end it, once.
            <<<'SQL'
            CREATE FUNCTION cases.guard_hold() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'holds are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.reason_code, NEW.message_id, NEW.review_on, NEW.placed_by, NEW.placed_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.reason_code, OLD.message_id, OLD.review_on, OLD.placed_by, OLD.placed_at)
                 OR OLD.ended_at IS NOT NULL THEN
                RAISE EXCEPTION 'a hold is never changed once placed or ended' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_hold BEFORE UPDATE OR DELETE ON cases.holds FOR EACH ROW EXECUTE FUNCTION cases.guard_hold()',

            <<<'SQL'
            CREATE FUNCTION cases.end_hold() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.holds h
              SET ended_at = clock_timestamp(),
                  outcome = CASE WHEN NEW.state = 'investigation' THEN 'resumed' ELSE 'case_closed' END
              WHERE h.case_id = NEW.id AND h.ended_at IS NULL;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.end_hold() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER cases_hold_ends AFTER UPDATE OF state ON cases.cases FOR EACH ROW
            WHEN (OLD.state = 'on_hold' AND NEW.state <> 'on_hold')
            EXECUTE FUNCTION cases.end_hold()
            SQL,

            // T9 with its reason, public reason and review date (screen C05).
            <<<'SQL'
            CREATE FUNCTION cases.put_on_hold(
                p_case_id uuid, p_reason_code text, p_public_reason text, p_language text, p_review_on date, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor uuid := access.current_staff_id();
              actor_role text := sla.staff_acts_as(ARRAY['supervisor', 'independent_queue_handler']);
              today date := sla.local_day(clock_timestamp());
              reason uuid;
              hold uuid;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only a supervisor or the queue handler puts a case on hold' USING ERRCODE = '42501';
              END IF;
              IF p_reason_code IS NULL OR p_reason_code NOT IN ('court_case', 'statutory_process') THEN
                RAISE EXCEPTION 'a hold is for a court case or a statutory process' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_public_reason IS NULL OR btrim(p_public_reason, E' \t\r\n') = '' THEN
                RAISE EXCEPTION 'a hold needs its public reason' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_review_on IS NULL OR p_review_on <= today OR p_review_on > today + 30 THEN
                RAISE EXCEPTION 'the review date is after today and at most 30 days ahead' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              PERFORM cases.apply_transition(c.id, 'put_on_hold', 'staff', actor, actor_role, p_reason_code, NULL, NULL, NULL, p_source_ip);
              reason := messaging.append(c, 'staff', actor, actor_role, p_public_reason, p_language, p_source_ip);

              INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by)
              VALUES (c.id, p_reason_code, reason, p_review_on, actor)
              RETURNING id INTO hold;
              RETURN hold;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.put_on_hold(uuid, text, text, text, date, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.put_on_hold(uuid, text, text, text, date, inet) TO gms_staff',

            // T9 without its details is refused; everything else is as before.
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
              IF p_action = 'put_on_hold' THEN
                RAISE EXCEPTION 'a hold needs its public reason and review date: use cases.put_on_hold' USING ERRCODE = 'invalid_parameter_value';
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

            'ALTER TABLE sla.escalation_events DROP CONSTRAINT escalation_events_trigger_check',
            "ALTER TABLE sla.escalation_events ADD CONSTRAINT escalation_events_trigger_check CHECK (trigger IN ('threshold', 'breach', 'transfer_cap', 'information_request', 'on_hold_review', 'reset'))",
            'ALTER TABLE sla.escalation_events DROP CONSTRAINT escalation_events_reason',
            <<<'SQL'
            ALTER TABLE sla.escalation_events ADD CONSTRAINT escalation_events_reason CHECK (CASE reason
                  WHEN 'half_time' THEN trigger = 'threshold' AND level = 0
                  WHEN 'at_risk' THEN trigger = 'threshold' AND level = 1
                  WHEN 'first_response_breach' THEN trigger = 'breach' AND level = 1
                  WHEN 'breach_with_reply' THEN trigger = 'breach' AND level = 2
                  WHEN 'breach_without_reply' THEN trigger = 'breach' AND level = 3
                  WHEN 'breach_over_7_days' THEN trigger = 'breach' AND level = 3
                  WHEN 'urgent_breach' THEN trigger = 'breach' AND level = 3
                  WHEN 'transfer_cap' THEN trigger = 'transfer_cap' AND level = 3
                  WHEN 'information_unanswered' THEN trigger = 'information_request' AND level = 1
                  WHEN 'hold_review_overdue' THEN trigger = 'on_hold_review' AND level = 1
                  WHEN 'left_breach' THEN trigger = 'reset' AND level = 0
                  ELSE false END)
            SQL,

            <<<'SQL'
            CREATE OR REPLACE FUNCTION sla.wanted_escalation(
                p_case cases.cases, p_at timestamptz,
                OUT level smallint, OUT trigger text, OUT reason text, OUT clock_id uuid, OUT in_breach boolean)
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r sla.case_clocks;
              f sla.case_clocks;
              r_due timestamptz;
              r_breach boolean;
              f_breach boolean;
              pct numeric;
            BEGIN
              in_breach := false;
              SELECT * INTO r FROM sla.case_clocks k
                WHERE k.case_id = p_case.id AND k.kind = 'resolution' AND k.stopped_at IS NULL;
              IF NOT FOUND THEN
                RETURN;
              END IF;
              SELECT * INTO f FROM sla.case_clocks k
                WHERE k.case_id = p_case.id AND k.kind = 'first_response' AND k.stopped_at IS NULL;

              r_due := sla.clock_due_at(r, p_at);
              r_breach := p_at > r_due;
              f_breach := false;
              IF f.id IS NOT NULL THEN
                f_breach := p_at > sla.clock_due_at(f, p_at);
              END IF;
              in_breach := r_breach OR f_breach;
              clock_id := r.id;

              IF r_breach AND NOT EXISTS (SELECT 1 FROM sla.interim_replies i WHERE i.clock_id = r.id AND i.sent_at <= p_at) THEN
                level := 3; trigger := 'breach'; reason := 'breach_without_reply';
              ELSIF r_breach AND p_at - r_due > interval '7 days' THEN
                level := 3; trigger := 'breach'; reason := 'breach_over_7_days';
              ELSIF p_case.is_urgent AND in_breach THEN
                level := 3; trigger := 'breach'; reason := 'urgent_breach';
                clock_id := CASE WHEN r_breach THEN r.id ELSE f.id END;
              ELSIF p_case.transfer_count >= cases.transfer_cap(p_case) THEN
                level := 3; trigger := 'transfer_cap'; reason := 'transfer_cap';
              ELSIF r_breach THEN
                level := 2; trigger := 'breach'; reason := 'breach_with_reply';
              ELSIF f_breach THEN
                level := 1; trigger := 'breach'; reason := 'first_response_breach'; clock_id := f.id;
              ELSIF EXISTS (SELECT 1 FROM messaging.information_requests q
                  WHERE q.case_id = p_case.id AND q.ended_at IS NULL
                    AND q.reminders_sent >= 2 AND q.last_reminder_at <= p_at - interval '1 day') THEN
                level := 1; trigger := 'information_request'; reason := 'information_unanswered';
              ELSIF EXISTS (SELECT 1 FROM cases.holds h
                  WHERE h.case_id = p_case.id AND h.ended_at IS NULL
                    AND sla.local_day(p_at) > sla.add_working_days(h.review_on, 3)) THEN
                level := 1; trigger := 'on_hold_review'; reason := 'hold_review_overdue';
              ELSE
                pct := sla.clock_used_pct(r, p_at);
                IF pct >= (SELECT v.at_risk_pct FROM sla.sla_policy_versions v WHERE v.id = r.policy_version_id) THEN
                  level := 1; trigger := 'threshold'; reason := 'at_risk';
                ELSIF pct >= 50 THEN
                  level := 0; trigger := 'threshold'; reason := 'half_time';
                ELSE
                  clock_id := NULL;
                END IF;
              END IF;
            END
            $$
            SQL,

            'ALTER TABLE cases.holds ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.holds FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.holds FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = holds.case_id))',
            'GRANT SELECT ON cases.holds TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION sla.wanted_escalation(
                p_case cases.cases, p_at timestamptz,
                OUT level smallint, OUT trigger text, OUT reason text, OUT clock_id uuid, OUT in_breach boolean)
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r sla.case_clocks;
              f sla.case_clocks;
              r_due timestamptz;
              r_breach boolean;
              f_breach boolean;
              pct numeric;
            BEGIN
              in_breach := false;
              SELECT * INTO r FROM sla.case_clocks k
                WHERE k.case_id = p_case.id AND k.kind = 'resolution' AND k.stopped_at IS NULL;
              IF NOT FOUND THEN
                RETURN;
              END IF;
              SELECT * INTO f FROM sla.case_clocks k
                WHERE k.case_id = p_case.id AND k.kind = 'first_response' AND k.stopped_at IS NULL;

              r_due := sla.clock_due_at(r, p_at);
              r_breach := p_at > r_due;
              f_breach := false;
              IF f.id IS NOT NULL THEN
                f_breach := p_at > sla.clock_due_at(f, p_at);
              END IF;
              in_breach := r_breach OR f_breach;
              clock_id := r.id;

              IF r_breach AND NOT EXISTS (SELECT 1 FROM sla.interim_replies i WHERE i.clock_id = r.id AND i.sent_at <= p_at) THEN
                level := 3; trigger := 'breach'; reason := 'breach_without_reply';
              ELSIF r_breach AND p_at - r_due > interval '7 days' THEN
                level := 3; trigger := 'breach'; reason := 'breach_over_7_days';
              ELSIF p_case.is_urgent AND in_breach THEN
                level := 3; trigger := 'breach'; reason := 'urgent_breach';
                clock_id := CASE WHEN r_breach THEN r.id ELSE f.id END;
              ELSIF p_case.transfer_count >= cases.transfer_cap(p_case) THEN
                level := 3; trigger := 'transfer_cap'; reason := 'transfer_cap';
              ELSIF r_breach THEN
                level := 2; trigger := 'breach'; reason := 'breach_with_reply';
              ELSIF f_breach THEN
                level := 1; trigger := 'breach'; reason := 'first_response_breach'; clock_id := f.id;
              ELSIF EXISTS (SELECT 1 FROM messaging.information_requests q
                  WHERE q.case_id = p_case.id AND q.ended_at IS NULL
                    AND q.reminders_sent >= 2 AND q.last_reminder_at <= p_at - interval '1 day') THEN
                level := 1; trigger := 'information_request'; reason := 'information_unanswered';
              ELSE
                pct := sla.clock_used_pct(r, p_at);
                IF pct >= (SELECT v.at_risk_pct FROM sla.sla_policy_versions v WHERE v.id = r.policy_version_id) THEN
                  level := 1; trigger := 'threshold'; reason := 'at_risk';
                ELSIF pct >= 50 THEN
                  level := 0; trigger := 'threshold'; reason := 'half_time';
                ELSE
                  clock_id := NULL;
                END IF;
              END IF;
            END
            $$
            SQL,
            'ALTER TABLE sla.escalation_events DROP CONSTRAINT escalation_events_reason',
            <<<'SQL'
            ALTER TABLE sla.escalation_events ADD CONSTRAINT escalation_events_reason CHECK (CASE reason
                  WHEN 'half_time' THEN trigger = 'threshold' AND level = 0
                  WHEN 'at_risk' THEN trigger = 'threshold' AND level = 1
                  WHEN 'first_response_breach' THEN trigger = 'breach' AND level = 1
                  WHEN 'breach_with_reply' THEN trigger = 'breach' AND level = 2
                  WHEN 'breach_without_reply' THEN trigger = 'breach' AND level = 3
                  WHEN 'breach_over_7_days' THEN trigger = 'breach' AND level = 3
                  WHEN 'urgent_breach' THEN trigger = 'breach' AND level = 3
                  WHEN 'transfer_cap' THEN trigger = 'transfer_cap' AND level = 3
                  WHEN 'information_unanswered' THEN trigger = 'information_request' AND level = 1
                  WHEN 'left_breach' THEN trigger = 'reset' AND level = 0
                  ELSE false END)
            SQL,
            'ALTER TABLE sla.escalation_events DROP CONSTRAINT escalation_events_trigger_check',
            "ALTER TABLE sla.escalation_events ADD CONSTRAINT escalation_events_trigger_check CHECK (trigger IN ('threshold', 'breach', 'transfer_cap', 'information_request', 'reset'))",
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
            'DROP FUNCTION cases.put_on_hold(uuid, text, text, text, date, inet)',
            'DROP TRIGGER cases_hold_ends ON cases.cases',
            'DROP FUNCTION cases.end_hold()',
            'DROP TABLE cases.holds',
            'DROP FUNCTION cases.guard_hold()',
        ]);
    }
};
