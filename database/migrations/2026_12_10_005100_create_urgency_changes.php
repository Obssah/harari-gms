<?php

use App\Database\OwnerMigration;

/*
| The urgent flag (issue #192; sla-escalation.md §2.3, §2.4;
| staff-console-map.md SetUrgent and ClearUrgent; Q64). Module M3, Lane 2.
|
| - cases.urgency_changes: one row each time the flag is set or cleared,
|   with who did it, in which role, and why. Append-only. The reason is
|   cleared when the case is tombstoned (#84), as for internal notes.
| - cases.set_urgent(case, urgent, reason, ip), for gms_staff. Setting
|   needs a triage officer, an officer or someone above them; clearing
|   needs a supervisor or someone above them (Q64). The case must be open
|   (not resolved or closed) and the reason 10 to 2000 characters. Audited
|   as case.urgent_set or case.urgent_cleared, with no text.
| - The flag changes the escalation ladder at once: any breach on an
|   urgent case goes to L3 (§5.1). It does not change a deadline: the
|   case keeps its policy version and clocks until a supervisor confirms
|   a clock change (§2.3), which is a later slice (Q64).
| - Staff read the changes through RLS, on the cases they can see.
*/

return new class extends OwnerMigration
{
    /** The roles that set the flag, most specific first (Q64). */
    private const SETTERS = "ARRAY['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head']";

    /** The roles that clear it (sla-escalation.md §2.4; Q64). */
    private const CLEARERS = "ARRAY['supervisor', 'office_head', 'grievance_office_head']";

    public function up(): void
    {
        $this->asOwner();
        $setters = self::SETTERS;
        $clearers = self::CLEARERS;

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.urgency_changes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                urgent boolean NOT NULL,
                reason text CHECK (reason IS NULL OR char_length(btrim(reason, E' \t\r\n')) BETWEEN 10 AND 2000),
                changed_by uuid NOT NULL REFERENCES access.staff_users (id),
                changed_role text NOT NULL,
                changed_at timestamptz NOT NULL DEFAULT clock_timestamp()
            )
            SQL,
            "COMMENT ON TABLE cases.urgency_changes IS 'Each time the urgent flag is set or cleared, and why (sla-escalation.md §2.4). Append-only. The reason is cleared when the case is tombstoned. Never granted to gms_citizen.'",
            'CREATE INDEX urgency_changes_case_idx ON cases.urgency_changes (case_id, changed_at)',

            // Never deleted or changed; the reason only goes, at the tombstone.
            <<<'SQL'
            CREATE FUNCTION cases.guard_urgency_change() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'urgency changes are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.urgent, NEW.changed_by, NEW.changed_role, NEW.changed_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.urgent, OLD.changed_by, OLD.changed_role, OLD.changed_at)
                 OR (NEW.reason IS NOT NULL AND NEW.reason IS DISTINCT FROM OLD.reason) THEN
                RAISE EXCEPTION 'urgency changes are never changed' USING ERRCODE = '55000';
              END IF;
              IF NEW.reason IS NULL AND OLD.reason IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = NEW.case_id AND c.tombstoned_at IS NOT NULL) THEN
                RAISE EXCEPTION 'a reason goes only at the tombstone' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_urgency_change BEFORE UPDATE OR DELETE ON cases.urgency_changes FOR EACH ROW EXECUTE FUNCTION cases.guard_urgency_change()',

            <<<'SQL'
            CREATE FUNCTION cases.urgency_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.urgency_changes SET reason = NULL WHERE case_id = NEW.id AND reason IS NOT NULL;
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER urgency_changes_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.urgency_tombstoned()
            SQL,

            <<<SQL
            CREATE FUNCTION cases.set_urgent(p_case_id uuid, p_urgent boolean, p_reason text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor_role text;
              change uuid;
            BEGIN
              IF p_urgent IS NULL THEN
                RAISE EXCEPTION 'say whether the case is urgent' USING ERRCODE = '22023';
              END IF;
              IF p_urgent THEN
                actor_role := sla.staff_acts_as({$setters});
                IF actor_role IS NULL THEN
                  RAISE EXCEPTION 'only triage, the officer or their seniors mark a case urgent' USING ERRCODE = '42501';
                END IF;
              ELSE
                actor_role := sla.staff_acts_as({$clearers});
                IF actor_role IS NULL THEN
                  RAISE EXCEPTION 'removing the urgent flag needs a supervisor' USING ERRCODE = '42501';
                END IF;
              END IF;

              SELECT * INTO c FROM cases.cases WHERE id = c.id FOR UPDATE;
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              IF c.state IN ('resolved', 'closed') THEN
                RAISE EXCEPTION 'the urgent flag changes only on an open case' USING ERRCODE = '55000';
              END IF;
              IF c.is_urgent = p_urgent THEN
                RAISE EXCEPTION 'the case is already %', CASE WHEN p_urgent THEN 'urgent' ELSE 'not urgent' END USING ERRCODE = '55000';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \\t\\r\\n')) NOT BETWEEN 10 AND 2000 THEN
                RAISE EXCEPTION 'the reason has 10 to 2000 characters' USING ERRCODE = '22023';
              END IF;

              UPDATE cases.cases SET is_urgent = p_urgent WHERE id = c.id;
              INSERT INTO cases.urgency_changes (case_id, urgent, reason, changed_by, changed_role)
              VALUES (c.id, p_urgent, btrim(p_reason, E' \\t\\r\\n'), access.current_staff_id(), actor_role)
              RETURNING id INTO change;

              PERFORM audit.append('staff', access.current_staff_id(), actor_role,
                CASE WHEN p_urgent THEN 'case.urgent_set' ELSE 'case.urgent_cleared' END, c.id,
                'cases.urgency_changes:' || change::text, '{}'::jsonb, p_source_ip);
              RETURN change;
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.set_urgent(uuid, boolean, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.set_urgent(uuid, boolean, text, inet) TO gms_staff',

            'ALTER TABLE cases.urgency_changes ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.urgency_changes FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.urgency_changes FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON cases.urgency_changes TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.set_urgent(uuid, boolean, text, inet)',
            'DROP TRIGGER urgency_changes_tombstone ON cases.cases',
            'DROP FUNCTION cases.urgency_tombstoned()',
            'DROP TABLE cases.urgency_changes',
            'DROP FUNCTION cases.guard_urgency_change()',
        ]);
    }
};
