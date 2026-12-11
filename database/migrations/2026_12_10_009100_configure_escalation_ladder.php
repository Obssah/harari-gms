<?php

use App\Database\OwnerMigration;

/*
| Configurable escalation ladders (D06; issue #280; sla-escalation.md §5;
| Q105).
|
| - sla.sla_policy_versions gains the ladder's own numbers, seeded with the
|   values the ladder used as constants until now:
|     half_time_pct               L0 reminder at this % of the resolution time (50)
|     late_days                   L3 when breached by more than these days (7)
|     hold_overdue_working_days   L1 when a hold's review date is passed by these working days (3)
|     no_action_working_days      L2 when L1 has stood these working days with no staff action (3)
|   at_risk_pct (L1) was already a policy number. A CHECK keeps the L0
|   reminder below the L1 threshold.
| - sla.wanted_escalation (as in 003800) reads them from the policy version
|   the case's resolution clock runs on, so a new version never alters a
|   clock already running (sla-escalation.md §2.3). The reason keys stay as
|   they are (breach_over_7_days names the rule, not the number).
| - sla.publish_policy_version (as in 002500) takes them like the other
|   numbers; numbers not given are copied from the version in force.
| - Rolling back puts the constants back and drops the four columns, with
|   the values of any version published since.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            ALTER TABLE sla.sla_policy_versions
                ADD COLUMN half_time_pct smallint NOT NULL DEFAULT 50 CHECK (half_time_pct BETWEEN 1 AND 98),
                ADD COLUMN late_days smallint NOT NULL DEFAULT 7 CHECK (late_days BETWEEN 1 AND 90),
                ADD COLUMN hold_overdue_working_days smallint NOT NULL DEFAULT 3 CHECK (hold_overdue_working_days BETWEEN 0 AND 30),
                ADD COLUMN no_action_working_days smallint NOT NULL DEFAULT 3 CHECK (no_action_working_days BETWEEN 1 AND 30),
                ADD CONSTRAINT sla_policy_versions_ladder CHECK (half_time_pct < at_risk_pct)
            SQL,
            "COMMENT ON COLUMN sla.sla_policy_versions.half_time_pct IS 'D06: the L0 reminder at this share of the resolution time used (Q105).'",
            "COMMENT ON COLUMN sla.sla_policy_versions.late_days IS 'D06: L3 once the resolution clock is breached by more than these days (Q105).'",
            "COMMENT ON COLUMN sla.sla_policy_versions.hold_overdue_working_days IS 'D06: L1 once a hold''s review date is passed by these working days (Q105).'",
            "COMMENT ON COLUMN sla.sla_policy_versions.no_action_working_days IS 'D06: L2 once L1 has stood these working days with no staff action (Q55, Q105).'",

            <<<'SQL'
            CREATE OR REPLACE FUNCTION sla.publish_policy_version(p_category uuid, p_priority text, p_numbers jsonb, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              numbers constant text[] := ARRAY['ack_paper_working_days', 'first_response_working_days', 'resolution_days',
                'appeal_days', 'rating_window_days', 'transfer_cap', 'no_reply_days_with_channel',
                'no_reply_days_without_channel', 'reopen_days', 'at_risk_pct', 'extension_max_days', 'extension_max_count',
                'half_time_pct', 'late_days', 'hold_overdue_working_days', 'no_action_working_days'];
              unknown text;
              policy uuid;
              base sla.sla_policy_versions;
              merged jsonb;
              v sla.sla_policy_versions;
            BEGIN
              IF actor IS NULL OR sla.staff_acts_as(ARRAY['administrator']) IS NULL THEN
                RAISE EXCEPTION 'only an administrator publishes SLA policies' USING ERRCODE = '42501';
              END IF;
              IF p_priority IS NULL OR p_priority NOT IN ('standard', 'urgent') THEN
                RAISE EXCEPTION 'priority is standard or urgent' USING ERRCODE = '22023';
              END IF;
              IF p_numbers IS NULL OR jsonb_typeof(p_numbers) <> 'object' THEN
                RAISE EXCEPTION 'the numbers are an object' USING ERRCODE = '22023';
              END IF;
              SELECT k INTO unknown FROM jsonb_object_keys(p_numbers) k WHERE k <> ALL (numbers) LIMIT 1;
              IF unknown IS NOT NULL THEN
                RAISE EXCEPTION 'unknown SLA number %', unknown USING ERRCODE = '22023';
              END IF;

              SELECT * INTO base FROM sla.sla_policy_versions
                WHERE id = sla.policy_version_for(p_category, p_priority = 'urgent');
              merged := (to_jsonb(base) - 'id' - 'policy_id' - 'version' - 'created_by' - 'created_at') || p_numbers;

              INSERT INTO sla.sla_policies (category_id, priority) VALUES (p_category, p_priority)
                ON CONFLICT (category_id, priority) DO NOTHING;
              SELECT id INTO policy FROM sla.sla_policies
                WHERE category_id IS NOT DISTINCT FROM p_category AND priority = p_priority;

              INSERT INTO sla.sla_policy_versions (
                policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
                appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel,
                no_reply_days_without_channel, reopen_days, at_risk_pct, extension_max_days, extension_max_count,
                half_time_pct, late_days, hold_overdue_working_days, no_action_working_days, created_by)
              SELECT policy,
                     coalesce((SELECT max(version) FROM sla.sla_policy_versions WHERE policy_id = policy), 0) + 1,
                     r.ack_paper_working_days, r.first_response_working_days, r.resolution_days,
                     r.appeal_days, r.rating_window_days, r.transfer_cap, r.no_reply_days_with_channel,
                     r.no_reply_days_without_channel, r.reopen_days, r.at_risk_pct, r.extension_max_days,
                     r.extension_max_count, r.half_time_pct, r.late_days, r.hold_overdue_working_days,
                     r.no_action_working_days, actor
              FROM jsonb_populate_record(NULL::sla.sla_policy_versions, merged) r
              RETURNING * INTO v;

              PERFORM audit.append('staff', actor, 'administrator', 'sla.policy_published', NULL,
                'sla.sla_policy_versions:' || v.id::text,
                jsonb_build_object('category', p_category, 'priority', p_priority, 'version', v.version,
                  'numbers', to_jsonb(v) - 'id' - 'policy_id' - 'version' - 'created_by' - 'created_at'),
                p_source_ip);

              RETURN v.id;
            END
            $$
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
              pv sla.sla_policy_versions;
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
              -- The ladder's numbers: those of the policy version the resolution clock runs on (D06, Q105).
              SELECT * INTO pv FROM sla.sla_policy_versions v WHERE v.id = r.policy_version_id;

              -- When the case last went from L0 to L1, unless it was reset since.
              -- A reset and a new L1 step share a moment; the reset comes first.
              SELECT max(e.occurred_at) INTO l1_since FROM sla.escalation_events e
                WHERE e.case_id = p_case.id AND e.level = 1
                  AND NOT EXISTS (SELECT 1 FROM sla.escalation_events z
                    WHERE z.case_id = p_case.id AND z.trigger = 'reset' AND z.occurred_at > e.occurred_at);
              -- L1 for more than no_action_working_days with no staff action (Q55, Q105).
              -- A separate IF: add_working_days must never see a NULL day.
              IF l1_since IS NOT NULL THEN
                no_action := sla.local_day(p_at) > sla.add_working_days(sla.local_day(l1_since), pv.no_action_working_days)
                  AND NOT EXISTS (SELECT 1 FROM audit.events a
                    WHERE a.case_id = p_case.id AND a.actor_kind = 'staff' AND a.occurred_at > l1_since);
              END IF;

              IF r_breach AND NOT EXISTS (SELECT 1 FROM sla.interim_replies i WHERE i.clock_id = r.id AND i.sent_at <= p_at) THEN
                level := 3; trigger := 'breach'; reason := 'breach_without_reply';
              ELSIF r_breach AND p_at - r_due > make_interval(days => pv.late_days) THEN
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
                    AND sla.local_day(p_at) > sla.add_working_days(h.review_on, pv.hold_overdue_working_days)) THEN
                level := 1; trigger := 'on_hold_review'; reason := 'hold_review_overdue';
              ELSE
                pct := sla.clock_used_pct(r, p_at);
                IF pct >= pv.at_risk_pct THEN
                  level := 1; trigger := 'threshold'; reason := 'at_risk';
                ELSIF pct >= pv.half_time_pct THEN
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

            <<<'SQL'
            CREATE OR REPLACE FUNCTION sla.publish_policy_version(p_category uuid, p_priority text, p_numbers jsonb, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              numbers constant text[] := ARRAY['ack_paper_working_days', 'first_response_working_days', 'resolution_days',
                'appeal_days', 'rating_window_days', 'transfer_cap', 'no_reply_days_with_channel',
                'no_reply_days_without_channel', 'reopen_days', 'at_risk_pct', 'extension_max_days', 'extension_max_count'];
              unknown text;
              policy uuid;
              base sla.sla_policy_versions;
              merged jsonb;
              v sla.sla_policy_versions;
            BEGIN
              IF actor IS NULL OR sla.staff_acts_as(ARRAY['administrator']) IS NULL THEN
                RAISE EXCEPTION 'only an administrator publishes SLA policies' USING ERRCODE = '42501';
              END IF;
              IF p_priority IS NULL OR p_priority NOT IN ('standard', 'urgent') THEN
                RAISE EXCEPTION 'priority is standard or urgent' USING ERRCODE = '22023';
              END IF;
              IF p_numbers IS NULL OR jsonb_typeof(p_numbers) <> 'object' THEN
                RAISE EXCEPTION 'the numbers are an object' USING ERRCODE = '22023';
              END IF;
              SELECT k INTO unknown FROM jsonb_object_keys(p_numbers) k WHERE k <> ALL (numbers) LIMIT 1;
              IF unknown IS NOT NULL THEN
                RAISE EXCEPTION 'unknown SLA number %', unknown USING ERRCODE = '22023';
              END IF;

              SELECT * INTO base FROM sla.sla_policy_versions
                WHERE id = sla.policy_version_for(p_category, p_priority = 'urgent');
              merged := (to_jsonb(base) - 'id' - 'policy_id' - 'version' - 'created_by' - 'created_at') || p_numbers;

              INSERT INTO sla.sla_policies (category_id, priority) VALUES (p_category, p_priority)
                ON CONFLICT (category_id, priority) DO NOTHING;
              SELECT id INTO policy FROM sla.sla_policies
                WHERE category_id IS NOT DISTINCT FROM p_category AND priority = p_priority;

              INSERT INTO sla.sla_policy_versions (
                policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
                appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel,
                no_reply_days_without_channel, reopen_days, at_risk_pct, extension_max_days, extension_max_count,
                created_by)
              SELECT policy,
                     coalesce((SELECT max(version) FROM sla.sla_policy_versions WHERE policy_id = policy), 0) + 1,
                     r.ack_paper_working_days, r.first_response_working_days, r.resolution_days,
                     r.appeal_days, r.rating_window_days, r.transfer_cap, r.no_reply_days_with_channel,
                     r.no_reply_days_without_channel, r.reopen_days, r.at_risk_pct, r.extension_max_days,
                     r.extension_max_count, actor
              FROM jsonb_populate_record(NULL::sla.sla_policy_versions, merged) r
              RETURNING * INTO v;

              PERFORM audit.append('staff', actor, 'administrator', 'sla.policy_published', NULL,
                'sla.sla_policy_versions:' || v.id::text,
                jsonb_build_object('category', p_category, 'priority', p_priority, 'version', v.version,
                  'numbers', to_jsonb(v) - 'id' - 'policy_id' - 'version' - 'created_by' - 'created_at'),
                p_source_ip);

              RETURN v.id;
            END
            $$
            SQL,

            'ALTER TABLE sla.sla_policy_versions DROP CONSTRAINT sla_policy_versions_ladder',
            'ALTER TABLE sla.sla_policy_versions DROP COLUMN half_time_pct, DROP COLUMN late_days, DROP COLUMN hold_overdue_working_days, DROP COLUMN no_action_working_days',
        ]);
    }
};
