<?php

use App\Database\OwnerMigration;

/*
| L1 with no action (issue #156; sla-escalation.md §5.1, the L2 row;
| data-model.md §3.3, the no_action trigger). Module M4, Lane 2.
|
| - sla.wanted_escalation (as replaced in 003700): a case whose L1 step
|   (the latest step to L1, with no reset after it) is more than 3
|   working days old, and with no audit event by staff on the
|   case since, wants L2 (the lead office's head), trigger no_action,
|   reason l1_no_action. It ranks after the L2 breach, before the L1 rules.
| - Working assumption (Q55): "action logged" is any audit event on the
|   case by a staff member.
| - It is not a breach: once staff act and no breach remains, the existing
|   reset returns the case to L0, and an L1 cause still present raises it
|   to L1 again, from which the 3 working days count anew.
| - Rolling back fails while l1_no_action events exist, as events are
|   never changed or removed.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE sla.escalation_events DROP CONSTRAINT escalation_events_trigger_check',
            "ALTER TABLE sla.escalation_events ADD CONSTRAINT escalation_events_trigger_check CHECK (trigger IN ('threshold', 'breach', 'transfer_cap', 'information_request', 'on_hold_review', 'no_action', 'reset'))",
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
                  WHEN 'l1_no_action' THEN trigger = 'no_action' AND level = 2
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
              l1_since timestamptz;
              no_action boolean := false;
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

              -- When the case last went from L0 to L1, unless it was reset since.
              -- A reset and a new L1 step share a moment; the reset comes first.
              SELECT max(e.occurred_at) INTO l1_since FROM sla.escalation_events e
                WHERE e.case_id = p_case.id AND e.level = 1
                  AND NOT EXISTS (SELECT 1 FROM sla.escalation_events z
                    WHERE z.case_id = p_case.id AND z.trigger = 'reset' AND z.occurred_at > e.occurred_at);
              -- L1 for more than 3 working days with no staff action (Q55).
              -- A separate IF: add_working_days must never see a NULL day.
              IF l1_since IS NOT NULL THEN
                no_action := sla.local_day(p_at) > sla.add_working_days(sla.local_day(l1_since), 3)
                  AND NOT EXISTS (SELECT 1 FROM audit.events a
                    WHERE a.case_id = p_case.id AND a.actor_kind = 'staff' AND a.occurred_at > l1_since);
              END IF;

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
              ELSIF no_action THEN
                level := 2; trigger := 'no_action'; reason := 'l1_no_action';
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
            'ALTER TABLE sla.escalation_events DROP CONSTRAINT escalation_events_trigger_check',
            "ALTER TABLE sla.escalation_events ADD CONSTRAINT escalation_events_trigger_check CHECK (trigger IN ('threshold', 'breach', 'transfer_cap', 'information_request', 'on_hold_review', 'reset'))",
        ]);
    }
};
