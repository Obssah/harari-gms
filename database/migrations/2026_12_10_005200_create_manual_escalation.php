<?php

use App\Database\OwnerMigration;

/*
| Manual escalation (issue #194; sla-escalation.md §5; staff-console-map.md
| C07 EscalateManually; data-model.md §3.3, the manual trigger; Q65).
| Module M4, Lane 2.
|
| - sla.escalate_manually(case, reason, ip), for gms_staff: an officer,
|   triage officer, queue handler, supervisor or office head raises the
|   case one level above both its own level and the person's: an officer
|   to L1, a supervisor to L2, an office head to L3 (Q65). The case must
|   have a running resolution clock, and the reason 10 to 2000
|   characters. The step is trigger manual, reason manual, and alerts
|   through sla.route_alert, so an excluded person is skipped (§5.2).
|   Audited as sla.escalated_manually, with no text.
| - sla.manual_escalations keeps who escalated, in which role, and why.
|   Append-only; the reason is cleared at the tombstone (#84).
| - sla.escalate_at (from 002800) no longer resets a case to L0 while a
|   manual step stands: one with no reset after it, while the resolution
|   clock runs. Once the clock stops, the reset works as before (Q65).
| - Rolling back fails while manual events exist, as events are never
|   changed or removed.
*/

return new class extends OwnerMigration
{
    /** The roles that escalate, most senior first: the person's own level counts (Q65). */
    private const ESCALATORS = "ARRAY['office_head', 'supervisor', 'case_officer', 'triage_officer', 'independent_queue_handler']";

    public function up(): void
    {
        $this->asOwner();
        $escalators = self::ESCALATORS;

        $this->run([
            'ALTER TABLE sla.escalation_events DROP CONSTRAINT escalation_events_trigger_check',
            "ALTER TABLE sla.escalation_events ADD CONSTRAINT escalation_events_trigger_check CHECK (trigger IN ('threshold', 'breach', 'transfer_cap', 'information_request', 'on_hold_review', 'no_action', 'manual', 'reset'))",
            'ALTER TABLE sla.escalation_events DROP CONSTRAINT escalation_events_reason',
            self::reasonCheck("\n                  WHEN 'manual' THEN trigger = 'manual' AND level BETWEEN 1 AND 3"),

            <<<'SQL'
            CREATE TABLE sla.manual_escalations (
                event_id uuid PRIMARY KEY REFERENCES sla.escalation_events (id),
                reason text CHECK (reason IS NULL OR char_length(btrim(reason, E' \t\r\n')) BETWEEN 10 AND 2000),
                escalated_by uuid NOT NULL REFERENCES access.staff_users (id),
                escalated_role text NOT NULL
            )
            SQL,
            "COMMENT ON TABLE sla.manual_escalations IS 'Who escalated a case by hand, in which role, and why (sla-escalation.md §5; Q65). Append-only. The reason is cleared when the case is tombstoned.'",

            // Never deleted or changed; the reason only goes, at the tombstone.
            <<<'SQL'
            CREATE FUNCTION sla.guard_manual_escalation() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'manual escalations are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.event_id, NEW.escalated_by, NEW.escalated_role) IS DISTINCT FROM (OLD.event_id, OLD.escalated_by, OLD.escalated_role)
                 OR (NEW.reason IS NOT NULL AND NEW.reason IS DISTINCT FROM OLD.reason) THEN
                RAISE EXCEPTION 'manual escalations are never changed' USING ERRCODE = '55000';
              END IF;
              IF NEW.reason IS NULL AND OLD.reason IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM sla.escalation_events e JOIN cases.cases c ON c.id = e.case_id
                                 WHERE e.id = NEW.event_id AND c.tombstoned_at IS NOT NULL) THEN
                RAISE EXCEPTION 'a reason goes only at the tombstone' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_manual_escalation BEFORE UPDATE OR DELETE ON sla.manual_escalations FOR EACH ROW EXECUTE FUNCTION sla.guard_manual_escalation()',

            <<<'SQL'
            CREATE FUNCTION sla.manual_escalations_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE sla.manual_escalations m SET reason = NULL
                FROM sla.escalation_events e
                WHERE e.id = m.event_id AND e.case_id = NEW.id AND m.reason IS NOT NULL;
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER manual_escalations_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION sla.manual_escalations_tombstoned()
            SQL,

            // A manual step stands while no reset came after it and the
            // resolution clock runs. A reset and a step can share a moment.
            <<<'SQL'
            CREATE FUNCTION sla.manual_step_stands(p_case uuid) RETURNS boolean
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (SELECT 1 FROM sla.escalation_events e
                       WHERE e.case_id = p_case AND e.trigger = 'manual'
                         AND NOT EXISTS (SELECT 1 FROM sla.escalation_events z
                           WHERE z.case_id = p_case AND z.trigger = 'reset' AND z.occurred_at > e.occurred_at))
                 AND EXISTS (SELECT 1 FROM sla.case_clocks k
                       WHERE k.case_id = p_case AND k.kind = 'resolution' AND k.stopped_at IS NULL)
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.manual_step_stands(uuid) FROM PUBLIC',

            self::escalateAt(' AND NOT sla.manual_step_stands(c.id)'),

            <<<SQL
            CREATE FUNCTION sla.escalate_manually(p_case uuid, p_reason text, p_source_ip inet) RETURNS smallint
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              c cases.cases := sla.visible_case(p_case);
              actor_role text := sla.staff_acts_as({$escalators});
              clock uuid;
              target smallint;
              ev uuid;
              alerted integer;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only the staff who handle cases escalate them' USING ERRCODE = '42501';
              END IF;

              SELECT * INTO c FROM cases.cases WHERE id = c.id FOR UPDATE;
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              SELECT k.id INTO clock FROM sla.case_clocks k
                WHERE k.case_id = c.id AND k.kind = 'resolution' AND k.stopped_at IS NULL;
              IF clock IS NULL THEN
                RAISE EXCEPTION 'only a case whose resolution clock runs is escalated' USING ERRCODE = '55000';
              END IF;
              target := greatest(c.escalation_level,
                CASE actor_role WHEN 'office_head' THEN 2 WHEN 'supervisor' THEN 1 ELSE 0 END) + 1;
              IF target > 3 THEN
                RAISE EXCEPTION 'the case is already at the top of the ladder' USING ERRCODE = '55000';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \\t\\r\\n')) NOT BETWEEN 10 AND 2000 THEN
                RAISE EXCEPTION 'the reason has 10 to 2000 characters' USING ERRCODE = '22023';
              END IF;

              INSERT INTO sla.escalation_events (case_id, clock_id, from_level, level, trigger, reason)
              VALUES (c.id, clock, c.escalation_level, target, 'manual', 'manual')
              RETURNING id INTO ev;
              INSERT INTO sla.manual_escalations (event_id, reason, escalated_by, escalated_role)
              VALUES (ev, btrim(p_reason, E' \\t\\r\\n'), access.current_staff_id(), actor_role);
              alerted := sla.route_alert(ev, c, target);
              UPDATE cases.cases SET escalation_level = target WHERE id = c.id;

              PERFORM audit.append('staff', access.current_staff_id(), actor_role, 'sla.escalated_manually', c.id,
                'sla.escalation_events:' || ev::text,
                jsonb_build_object('from_level', c.escalation_level, 'level', target, 'alerted', alerted), p_source_ip);
              RETURN target;
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.escalate_manually(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.escalate_manually(uuid, text, inet) TO gms_staff',

            'ALTER TABLE sla.manual_escalations ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE sla.manual_escalations FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON sla.manual_escalations FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM sla.escalation_events e WHERE e.id = event_id))',
            'GRANT SELECT ON sla.manual_escalations TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION sla.escalate_manually(uuid, text, inet)',
            self::escalateAt(''),
            'DROP FUNCTION sla.manual_step_stands(uuid)',
            'DROP TRIGGER manual_escalations_tombstone ON cases.cases',
            'DROP FUNCTION sla.manual_escalations_tombstoned()',
            'DROP TABLE sla.manual_escalations',
            'DROP FUNCTION sla.guard_manual_escalation()',
            'ALTER TABLE sla.escalation_events DROP CONSTRAINT escalation_events_reason',
            self::reasonCheck(''),
            'ALTER TABLE sla.escalation_events DROP CONSTRAINT escalation_events_trigger_check',
            "ALTER TABLE sla.escalation_events ADD CONSTRAINT escalation_events_trigger_check CHECK (trigger IN ('threshold', 'breach', 'transfer_cap', 'information_request', 'on_hold_review', 'no_action', 'reset'))",
        ]);
    }

    /** The reasons each trigger gives (as in 003800), with $manual added. */
    private static function reasonCheck(string $manual): string
    {
        return <<<SQL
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
                  WHEN 'l1_no_action' THEN trigger = 'no_action' AND level = 2{$manual}
                  WHEN 'left_breach' THEN trigger = 'reset' AND level = 0
                  ELSE false END)
            SQL;
    }

    /** sla.escalate_at as in 002800, with $keep added to the reset's condition. */
    private static function escalateAt(string $keep): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION sla.escalate_at(p_case uuid, p_at timestamptz) RETURNS smallint
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS \$\$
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
              IF cur > 0 AND NOT coalesce(w.in_breach, false) AND coalesce(w.level, -1) < cur{$keep} THEN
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
            \$\$
            SQL;
    }
};
