<?php

use App\Database\OwnerMigration;

/*
| The escalation ladder (issue #127; sla-escalation.md §5; FM-039;
| data-model.md §3.3). Module M4, Lane 2.
|
| - The worker runs sla.escalate() on every case with a running clock or a
|   raised level, every 15 minutes (gms:sla-escalate). It never changes the
|   state or a deadline.
| - The level the case should be at comes from its running clocks:
|     L0  50 % of the resolution time used: a reminder, once per clock run
|     L1  the policy's at-risk share used; the first-response clock breached
|     L2  the resolution clock breached with an interim reply
|     L3  breached without an interim reply; breached by more than 7 days;
|         any breach on an urgent case; the transfer cap reached
|   "Used" is the time since the start less paused time, over the time the
|   clock allows with no pauses and its extensions (as SlaHealth). A clock
|   is breached once now is past the deadline it would have if its open
|   pauses ended now.
| - The level only goes up. It returns to L0 only when the case is in no
|   breach and should be lower; a reset alerts nobody.
| - Recipients come from role assignments (Q50 for the roles the design
|   leaves open). Exclusions come first: an excluded person is never
|   alerted, and is recorded in sla.escalation_skips. When nobody is left
|   at a level, the alert goes to the next level up (rule 8).
| - sla.escalation_skips is read only by an auditor or the DPO, under
|   app.purpose = 'audit_review', and never by the skipped person.
| - Not yet: the on-hold review date, the second information-request
|   reminder and "L1 open for 3 working days with no action" (they need
|   M5 messages, notes and tasks), manual escalation, and configurable
|   ladders (screen D06).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE sla.escalation_events (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                clock_id uuid REFERENCES sla.case_clocks (id),
                from_level smallint NOT NULL CHECK (from_level BETWEEN 0 AND 3),
                level smallint NOT NULL CHECK (level BETWEEN 0 AND 3),
                trigger text NOT NULL CHECK (trigger IN ('threshold', 'breach', 'transfer_cap', 'reset')),
                reason text NOT NULL,
                occurred_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT escalation_events_reason CHECK (CASE reason
                  WHEN 'half_time' THEN trigger = 'threshold' AND level = 0
                  WHEN 'at_risk' THEN trigger = 'threshold' AND level = 1
                  WHEN 'first_response_breach' THEN trigger = 'breach' AND level = 1
                  WHEN 'breach_with_reply' THEN trigger = 'breach' AND level = 2
                  WHEN 'breach_without_reply' THEN trigger = 'breach' AND level = 3
                  WHEN 'breach_over_7_days' THEN trigger = 'breach' AND level = 3
                  WHEN 'urgent_breach' THEN trigger = 'breach' AND level = 3
                  WHEN 'transfer_cap' THEN trigger = 'transfer_cap' AND level = 3
                  WHEN 'left_breach' THEN trigger = 'reset' AND level = 0
                  ELSE false END),
                CONSTRAINT escalation_events_only_up CHECK (CASE trigger
                  WHEN 'reset' THEN from_level > 0
                  ELSE level > from_level OR (level = 0 AND from_level = 0) END)
            )
            SQL,
            "COMMENT ON TABLE sla.escalation_events IS 'One row per escalation step (sla-escalation.md §5). The level only goes up; a reset returns it to L0 when the case leaves the breach condition.'",
            'CREATE INDEX escalation_events_case_idx ON sla.escalation_events (case_id)',
            'CREATE INDEX escalation_events_clock_idx ON sla.escalation_events (clock_id)',

            <<<'SQL'
            CREATE TABLE sla.escalation_alerts (
                event_id uuid NOT NULL REFERENCES sla.escalation_events (id),
                staff_id uuid NOT NULL REFERENCES access.staff_users (id),
                at_level smallint NOT NULL CHECK (at_level BETWEEN 0 AND 3),
                PRIMARY KEY (event_id, staff_id)
            )
            SQL,
            'CREATE INDEX escalation_alerts_staff_idx ON sla.escalation_alerts (staff_id)',

            <<<'SQL'
            CREATE TABLE sla.escalation_skips (
                event_id uuid NOT NULL REFERENCES sla.escalation_events (id),
                staff_id uuid NOT NULL REFERENCES access.staff_users (id),
                at_level smallint NOT NULL CHECK (at_level BETWEEN 0 AND 3),
                PRIMARY KEY (event_id, staff_id)
            )
            SQL,
            "COMMENT ON TABLE sla.escalation_skips IS 'Excluded people passed over (sla-escalation.md §5.2). Read under app.purpose = audit_review only, never in case work (data-model.md §3.3).'",

            'CREATE TRIGGER escalation_events_never_change BEFORE UPDATE OR DELETE ON sla.escalation_events FOR EACH ROW EXECUTE FUNCTION sla.refuse_change()',
            'CREATE TRIGGER escalation_alerts_never_change BEFORE UPDATE OR DELETE ON sla.escalation_alerts FOR EACH ROW EXECUTE FUNCTION sla.refuse_change()',
            'CREATE TRIGGER escalation_skips_never_change BEFORE UPDATE OR DELETE ON sla.escalation_skips FOR EACH ROW EXECUTE FUNCTION sla.refuse_change()',

            // ---------------------------------------------------------------
            // Where a clock stands at a moment
            // ---------------------------------------------------------------
            // Its pauses, open ones ended at p_at, from its start.
            <<<'SQL'
            CREATE FUNCTION sla.clock_paused(p_clock sla.case_clocks, p_at timestamptz) RETURNS tstzmultirange
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce(range_agg(tstzrange(p.from_at, greatest(p.from_at, coalesce(p.to_at, p_at)))), '{}')
                     * tstzmultirange(tstzrange(p_clock.started_at, NULL))
              FROM sla.clock_pauses p WHERE p.clock_id = p_clock.id
            $$
            SQL,

            // The deadline the clock would have if its open pauses ended at
            // p_at. Never earlier than the stored one.
            <<<'SQL'
            CREATE FUNCTION sla.clock_due_at(p_clock sla.case_clocks, p_at timestamptz) RETURNS timestamptz
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT greatest(p_clock.due_at, sla.end_of_day(sla.local_day(
                sla.deadline(p_clock.started_at, p_clock.kind = 'first_response',
                  sla.clock_days(p_clock.kind, p_clock.policy_version_id), sla.clock_paused(p_clock, p_at)))
                + p_clock.extension_days))
            $$
            SQL,

            // The share of its time a clock has used at p_at, in per cent.
            <<<'SQL'
            CREATE FUNCTION sla.clock_used_pct(p_clock sla.case_clocks, p_at timestamptz) RETURNS numeric
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT 100 * (extract(epoch FROM p_at - p_clock.started_at)
                       - coalesce((SELECT sum(extract(epoch FROM upper(r) - lower(r)))
                                   FROM unnest(sla.clock_paused(p_clock, p_at) * tstzmultirange(tstzrange(NULL, p_at))) r), 0))
                     / extract(epoch FROM sla.end_of_day(sla.local_day(
                         sla.deadline(p_clock.started_at, p_clock.kind = 'first_response',
                           sla.clock_days(p_clock.kind, p_clock.policy_version_id), '{}'))
                         + p_clock.extension_days) - p_clock.started_at)
            $$
            SQL,

            // ---------------------------------------------------------------
            // The level a case should be at (sla-escalation.md §5.1)
            // ---------------------------------------------------------------
            <<<'SQL'
            CREATE FUNCTION sla.wanted_escalation(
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
              ELSIF p_case.transfer_count >= cases.transfer_cap() THEN
                level := 3; trigger := 'transfer_cap'; reason := 'transfer_cap';
              ELSIF r_breach THEN
                level := 2; trigger := 'breach'; reason := 'breach_with_reply';
              ELSIF f_breach THEN
                level := 1; trigger := 'breach'; reason := 'first_response_breach'; clock_id := f.id;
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

            // Who is alerted at a level, before exclusions (Q50).
            <<<'SQL'
            CREATE FUNCTION sla.escalation_candidates(p_case cases.cases, p_level smallint) RETURNS SETOF uuid
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT DISTINCT a.staff_user_id
              FROM access.role_assignments a
              JOIN access.staff_users s ON s.id = a.staff_user_id AND s.status = 'active'
              WHERE now() <@ tstzrange(a.valid_from, a.valid_to)
                AND CASE
                  -- senior-official cases stay in the independent queue
                  WHEN p_case.sensitivity = 'senior_official' THEN CASE p_level
                    WHEN 0 THEN a.role = 'independent_queue_handler'
                    WHEN 3 THEN a.role = 'grievance_office_head'
                    ELSE a.role = 'supervisor' AND a.scope_kind = 'independent_queue' END
                  -- not yet routed: triage
                  WHEN p_case.state IN ('registered', 'triage') OR p_case.lead_office_id IS NULL THEN CASE p_level
                    WHEN 0 THEN a.role = 'triage_officer'
                    WHEN 1 THEN a.role = 'supervisor' AND a.scope_kind = 'region'
                    ELSE a.role = 'grievance_office_head' END
                  ELSE CASE p_level
                    WHEN 0 THEN a.role = 'case_officer' AND a.scope_kind = 'office' AND a.scope_id = p_case.lead_office_id
                    WHEN 1 THEN a.role = 'supervisor' AND a.scope_kind = 'office' AND a.scope_id = p_case.lead_office_id
                    WHEN 2 THEN a.role = 'office_head' AND a.scope_kind = 'office' AND a.scope_id = p_case.lead_office_id
                    ELSE a.role = 'grievance_office_head' END
                END
            $$
            SQL,

            // Alert the level's people, skipping the excluded; when nobody is
            // left, the next level up (rule 8). Returns the number alerted.
            <<<'SQL'
            CREATE FUNCTION sla.route_alert(p_event uuid, p_case cases.cases, p_level smallint) RETURNS integer
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              lvl smallint := p_level;
              n integer;
            BEGIN
              WHILE lvl <= 3 LOOP
                INSERT INTO sla.escalation_skips (event_id, staff_id, at_level)
                SELECT p_event, c, lvl FROM sla.escalation_candidates(p_case, lvl) c
                WHERE EXISTS (SELECT 1 FROM cases.case_exclusions e WHERE e.case_id = p_case.id AND e.staff_id = c)
                ON CONFLICT DO NOTHING;

                INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level)
                SELECT p_event, c, lvl FROM sla.escalation_candidates(p_case, lvl) c
                WHERE NOT EXISTS (SELECT 1 FROM cases.case_exclusions e WHERE e.case_id = p_case.id AND e.staff_id = c)
                ON CONFLICT DO NOTHING;
                GET DIAGNOSTICS n = ROW_COUNT;
                IF n > 0 THEN
                  RETURN n;
                END IF;
                lvl := lvl + 1;
              END LOOP;
              RETURN 0;
            END
            $$
            SQL,

            // One step for one case at p_at. Returns the case's level after it.
            <<<'SQL'
            CREATE FUNCTION sla.escalate_at(p_case uuid, p_at timestamptz) RETURNS smallint
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              w record;
              cur smallint;
              ev uuid;
              alerted integer;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              cur := c.escalation_level;
              SELECT * INTO w FROM sla.wanted_escalation(c, p_at);

              -- Back to L0 once the case is in no breach and should be lower.
              IF cur > 0 AND NOT coalesce(w.in_breach, false) AND coalesce(w.level, -1) < cur THEN
                INSERT INTO sla.escalation_events (case_id, clock_id, from_level, level, trigger, reason, occurred_at)
                VALUES (c.id, w.clock_id, cur, 0, 'reset', 'left_breach', p_at);
                UPDATE cases.cases SET escalation_level = 0 WHERE id = c.id;
                PERFORM audit.append('system', NULL, NULL, 'sla.escalation_reset', c.id, 'cases.cases:' || c.id::text,
                  jsonb_build_object('from_level', cur, 'level', 0), NULL);
                cur := 0;
              END IF;

              IF w.level IS NULL OR w.level < cur THEN
                RETURN cur;
              END IF;
              IF w.level = cur AND (cur > 0 OR EXISTS (
                  SELECT 1 FROM sla.escalation_events e WHERE e.clock_id = w.clock_id AND e.reason = 'half_time')) THEN
                RETURN cur;
              END IF;

              INSERT INTO sla.escalation_events (case_id, clock_id, from_level, level, trigger, reason, occurred_at)
              VALUES (c.id, w.clock_id, cur, w.level, w.trigger, w.reason, p_at)
              RETURNING id INTO ev;
              alerted := sla.route_alert(ev, c, w.level);
              IF w.level > cur THEN
                UPDATE cases.cases SET escalation_level = w.level WHERE id = c.id;
              END IF;
              PERFORM audit.append('system', NULL, NULL, 'sla.escalated', c.id, 'cases.cases:' || c.id::text,
                jsonb_build_object('from_level', cur, 'level', w.level, 'trigger', w.trigger, 'reason', w.reason,
                  'alerted', alerted, 'skipped', (SELECT count(*) FROM sla.escalation_skips k WHERE k.event_id = ev)),
                NULL);
              RETURN w.level;
            END
            $$
            SQL,

            // The worker's entry points. SECURITY DEFINER: the worker reads
            // no role assignments or exclusions and writes no case.
            <<<'SQL'
            CREATE FUNCTION sla.escalate(p_case uuid) RETURNS smallint
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$ SELECT sla.escalate_at(p_case, now()) $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.escalate(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.escalate(uuid) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION sla.cases_to_escalate() RETURNS SETOF uuid
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT c.id FROM cases.cases c
              WHERE c.escalation_level > 0
                 OR EXISTS (SELECT 1 FROM sla.case_clocks k
                            WHERE k.case_id = c.id AND k.kind = 'resolution' AND k.stopped_at IS NULL)
              ORDER BY c.id
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.cases_to_escalate() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.cases_to_escalate() TO gms_worker',

            'REVOKE EXECUTE ON FUNCTION sla.escalate_at(uuid, timestamptz) FROM PUBLIC',
            'REVOKE EXECUTE ON FUNCTION sla.route_alert(uuid, cases.cases, smallint) FROM PUBLIC',
            'REVOKE EXECUTE ON FUNCTION sla.escalation_candidates(cases.cases, smallint) FROM PUBLIC',
            'REVOKE EXECUTE ON FUNCTION sla.wanted_escalation(cases.cases, timestamptz) FROM PUBLIC',

            // ---------------------------------------------------------------
            // Who reads what
            // ---------------------------------------------------------------
            'ALTER TABLE sla.escalation_events ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE sla.escalation_alerts ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE sla.escalation_skips ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON sla.escalation_events FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'CREATE POLICY case_visible ON sla.escalation_alerts FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM sla.escalation_events e WHERE e.id = event_id))',
            <<<'SQL'
            CREATE POLICY audit_review ON sla.escalation_skips FOR SELECT TO gms_staff USING (
              current_setting('app.purpose', true) = 'audit_review'
              AND audit.staff_reviews_audit()
              AND staff_id IS DISTINCT FROM access.current_staff_id())
            SQL,
            'CREATE POLICY worker_reads ON sla.escalation_events FOR SELECT TO gms_worker USING (true)',
            'CREATE POLICY worker_reads ON sla.escalation_alerts FOR SELECT TO gms_worker USING (true)',
            'GRANT SELECT ON sla.escalation_events, sla.escalation_alerts, sla.escalation_skips TO gms_staff',
            'GRANT SELECT ON sla.escalation_events, sla.escalation_alerts TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION sla.cases_to_escalate()',
            'DROP FUNCTION sla.escalate(uuid)',
            'DROP FUNCTION sla.escalate_at(uuid, timestamptz)',
            'DROP FUNCTION sla.route_alert(uuid, cases.cases, smallint)',
            'DROP FUNCTION sla.escalation_candidates(cases.cases, smallint)',
            'DROP FUNCTION sla.wanted_escalation(cases.cases, timestamptz)',
            'DROP FUNCTION sla.clock_used_pct(sla.case_clocks, timestamptz)',
            'DROP FUNCTION sla.clock_due_at(sla.case_clocks, timestamptz)',
            'DROP FUNCTION sla.clock_paused(sla.case_clocks, timestamptz)',
            'DROP TABLE sla.escalation_skips',
            'DROP TABLE sla.escalation_alerts',
            'DROP TABLE sla.escalation_events',
        ]);
    }
};
