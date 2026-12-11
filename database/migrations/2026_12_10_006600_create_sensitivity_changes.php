<?php

use App\Database\OwnerMigration;

/*
| A case's sensitivity (issue #222; staff-console-map.md C06
| SetSensitivity; domain-model.md §3 rule 5 and §5; Q79). Module M3.
|
| - cases.sensitivity_changes: one row each time a case's sensitivity
|   changes, with the old and new value, who did it, in which role, and
|   why. Append-only. The reason is cleared when the case is tombstoned
|   (#84), as for the urgent flag.
| - cases.set_sensitivity(case, sensitivity, reason, ip), for gms_staff.
|   The levels rank normal, then sensitive, then sea_sh and
|   senior_official side by side. Raising a case needs a triage officer,
|   an officer or someone above them, as for the urgent flag. Lowering it,
|   or moving it between sea_sh and senior_official, needs a supervisor or
|   someone above them and a step-up for case.sensitivity_lower (rule 5:
|   "only goes up without a supervisor's recorded reason"). Every change
|   has a reason of 10 to 2000 characters. Any state, closed included,
|   but never a tombstoned case. Audited as case.sensitivity_changed, with
|   the two values and no text.
| - The person must see the case before the change. A case made
|   senior_official leaves every view but the independent queue's at once
|   (cases.staff_can_see), so the person who raised it may lose sight of
|   it; only an independent-queue supervisor can lower it again.
| - Staff read the changes through RLS, on the cases they can see.
*/

return new class extends OwnerMigration
{
    /** The roles that raise a case's sensitivity (Q79, as SetUrgent in Q64). */
    private const RAISERS = "ARRAY['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head']";

    /** The roles that lower it, or move it sideways (domain-model.md §3 rule 5; Q79). */
    private const LOWERERS = "ARRAY['supervisor', 'office_head', 'grievance_office_head']";

    public function up(): void
    {
        $this->asOwner();
        $raisers = self::RAISERS;
        $lowerers = self::LOWERERS;

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.sensitivity_changes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                from_sensitivity text NOT NULL CHECK (from_sensitivity IN ('normal', 'sensitive', 'sea_sh', 'senior_official')),
                to_sensitivity text NOT NULL CHECK (to_sensitivity IN ('normal', 'sensitive', 'sea_sh', 'senior_official')),
                reason text CHECK (reason IS NULL OR char_length(btrim(reason, E' \t\r\n')) BETWEEN 10 AND 2000),
                changed_by uuid NOT NULL REFERENCES access.staff_users (id),
                changed_role text NOT NULL,
                changed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT sensitivity_changes_change CHECK (from_sensitivity <> to_sensitivity)
            )
            SQL,
            "COMMENT ON TABLE cases.sensitivity_changes IS 'Each change of a case''s sensitivity, and why (domain-model.md §3 rule 5; Q79). Append-only. The reason is cleared when the case is tombstoned. Never granted to gms_citizen.'",
            'CREATE INDEX sensitivity_changes_case_idx ON cases.sensitivity_changes (case_id, changed_at)',

            // Never deleted or changed; the reason only goes, at the tombstone.
            <<<'SQL'
            CREATE FUNCTION cases.guard_sensitivity_change() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'sensitivity changes are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.from_sensitivity, NEW.to_sensitivity, NEW.changed_by, NEW.changed_role, NEW.changed_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.from_sensitivity, OLD.to_sensitivity, OLD.changed_by, OLD.changed_role, OLD.changed_at)
                 OR (NEW.reason IS NOT NULL AND NEW.reason IS DISTINCT FROM OLD.reason) THEN
                RAISE EXCEPTION 'sensitivity changes are never changed' USING ERRCODE = '55000';
              END IF;
              IF NEW.reason IS NULL AND OLD.reason IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = NEW.case_id AND c.tombstoned_at IS NOT NULL) THEN
                RAISE EXCEPTION 'a reason goes only at the tombstone' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_sensitivity_change BEFORE UPDATE OR DELETE ON cases.sensitivity_changes FOR EACH ROW EXECUTE FUNCTION cases.guard_sensitivity_change()',

            <<<'SQL'
            CREATE FUNCTION cases.sensitivity_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.sensitivity_changes SET reason = NULL WHERE case_id = NEW.id AND reason IS NOT NULL;
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER sensitivity_changes_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.sensitivity_tombstoned()
            SQL,

            // normal 0, sensitive 1, sea_sh and senior_official 2 (Q79).
            <<<'SQL'
            CREATE FUNCTION cases.sensitivity_rank(p_sensitivity text) RETURNS smallint
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE p_sensitivity WHEN 'normal' THEN 0 WHEN 'sensitive' THEN 1 WHEN 'sea_sh' THEN 2 WHEN 'senior_official' THEN 2 END::smallint
            $$
            SQL,

            <<<SQL
            CREATE FUNCTION cases.set_sensitivity(p_case_id uuid, p_sensitivity text, p_reason text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              raising boolean;
              actor_role text;
              change uuid;
            BEGIN
              IF p_sensitivity IS NULL OR p_sensitivity NOT IN ('normal', 'sensitive', 'sea_sh', 'senior_official') THEN
                RAISE EXCEPTION 'the sensitivity is normal, sensitive, sea_sh or senior_official' USING ERRCODE = '22023';
              END IF;

              SELECT * INTO c FROM cases.cases WHERE id = c.id FOR UPDATE;
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              IF c.sensitivity = p_sensitivity THEN
                RAISE EXCEPTION 'the case is already %', p_sensitivity USING ERRCODE = '55000';
              END IF;

              raising := cases.sensitivity_rank(p_sensitivity) > cases.sensitivity_rank(c.sensitivity);
              IF raising THEN
                actor_role := sla.staff_acts_as({$raisers});
                IF actor_role IS NULL THEN
                  RAISE EXCEPTION 'only triage, the officer or their seniors raise a case''s sensitivity' USING ERRCODE = '42501';
                END IF;
              ELSE
                actor_role := sla.staff_acts_as({$lowerers});
                IF actor_role IS NULL THEN
                  RAISE EXCEPTION 'lowering a case''s sensitivity needs a supervisor' USING ERRCODE = '42501';
                END IF;
              END IF;

              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \\t\\r\\n')) NOT BETWEEN 10 AND 2000 THEN
                RAISE EXCEPTION 'the reason has 10 to 2000 characters' USING ERRCODE = '22023';
              END IF;
              IF NOT raising THEN
                PERFORM access.use_step_up('case.sensitivity_lower', c.id);
              END IF;

              UPDATE cases.cases SET sensitivity = p_sensitivity WHERE id = c.id;
              INSERT INTO cases.sensitivity_changes (case_id, from_sensitivity, to_sensitivity, reason, changed_by, changed_role)
              VALUES (c.id, c.sensitivity, p_sensitivity, btrim(p_reason, E' \\t\\r\\n'), access.current_staff_id(), actor_role)
              RETURNING id INTO change;

              PERFORM audit.append('staff', access.current_staff_id(), actor_role, 'case.sensitivity_changed', c.id,
                'cases.sensitivity_changes:' || change::text,
                jsonb_build_object('from', c.sensitivity, 'to', p_sensitivity), p_source_ip);
              RETURN change;
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.set_sensitivity(uuid, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.set_sensitivity(uuid, text, text, inet) TO gms_staff',

            'ALTER TABLE cases.sensitivity_changes ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.sensitivity_changes FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.sensitivity_changes FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON cases.sensitivity_changes TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.set_sensitivity(uuid, text, text, inet)',
            'DROP FUNCTION cases.sensitivity_rank(text)',
            'DROP TRIGGER sensitivity_changes_tombstone ON cases.cases',
            'DROP FUNCTION cases.sensitivity_tombstoned()',
            'DROP TABLE cases.sensitivity_changes',
            'DROP FUNCTION cases.guard_sensitivity_change()',
        ]);
    }
};
