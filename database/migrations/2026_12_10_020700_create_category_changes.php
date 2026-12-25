<?php

use App\Database\OwnerMigration;

/*
| Setting a case's category from the staff site (issue #1165; T3 of
| staff-console-map.md, "Lead office, category, sensitivity, urgent";
| screens C06 and C05; Q306). Module M3, Lane 2.
|
| - cases.category_changes: one row each time a case's category is set or
|   changed, with the category before and after, who did it, in which
|   role, and why. Append-only. The reason is cleared when the case is
|   tombstoned (#84), as for the urgent flag.
| - cases.set_case_category(case, category, reason, ip), for gms_staff.
|   It needs a triage officer, the independent queue's handler, or a
|   supervisor, office head or Grievance Office head (Q306), who can see
|   the case. The case must be open (not resolved or closed). Setting the
|   first category needs no reason; changing one needs a reason of 10 to
|   2000 characters. Audited as case.category_set, with both category ids
|   and no text.
| - Only a category the citizen site offers: the trigger
|   check_case_category still refuses a closed one, or one with active
|   children (23514, "category: ..."), and the foreign key an unknown one.
| - The category does not move a deadline. The case keeps its SLA policy
|   version and clocks until a supervisor confirms a clock change
|   (sla-escalation.md §2.3; #198), as after the urgent flag.
| - Staff read the changes through RLS, on the cases they can see.
*/

return new class extends OwnerMigration
{
    /** The roles that set or change the category, most specific first (Q306). */
    private const SETTERS = "ARRAY['triage_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head']";

    public function up(): void
    {
        $this->asOwner();
        $setters = self::SETTERS;

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.category_changes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                from_category_id uuid REFERENCES config.categories (id),
                to_category_id uuid NOT NULL REFERENCES config.categories (id),
                reason text CHECK (reason IS NULL OR char_length(btrim(reason, E' \t\r\n')) BETWEEN 10 AND 2000),
                changed_by uuid NOT NULL REFERENCES access.staff_users (id),
                changed_role text NOT NULL,
                changed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT category_changes_differ CHECK (from_category_id IS DISTINCT FROM to_category_id)
            )
            SQL,
            "COMMENT ON TABLE cases.category_changes IS 'Each time staff set or change a case''s category, and why (T3; Q306). Append-only. The reason is cleared when the case is tombstoned. Never granted to gms_citizen.'",
            'CREATE INDEX category_changes_case_idx ON cases.category_changes (case_id, changed_at)',

            // Never deleted or changed; the reason only goes, at the tombstone.
            <<<'SQL'
            CREATE FUNCTION cases.guard_category_change() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'category changes are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.from_category_id, NEW.to_category_id, NEW.changed_by, NEW.changed_role, NEW.changed_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.from_category_id, OLD.to_category_id, OLD.changed_by, OLD.changed_role, OLD.changed_at)
                 OR (NEW.reason IS NOT NULL AND NEW.reason IS DISTINCT FROM OLD.reason) THEN
                RAISE EXCEPTION 'category changes are never changed' USING ERRCODE = '55000';
              END IF;
              IF NEW.reason IS NULL AND OLD.reason IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = NEW.case_id AND c.tombstoned_at IS NOT NULL) THEN
                RAISE EXCEPTION 'a reason goes only at the tombstone' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_category_change BEFORE UPDATE OR DELETE ON cases.category_changes FOR EACH ROW EXECUTE FUNCTION cases.guard_category_change()',

            <<<'SQL'
            CREATE FUNCTION cases.category_changes_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.category_changes SET reason = NULL WHERE case_id = NEW.id AND reason IS NOT NULL;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.category_changes_tombstoned() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER category_changes_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.category_changes_tombstoned()
            SQL,

            <<<SQL
            CREATE FUNCTION cases.set_case_category(p_case_id uuid, p_category_id uuid, p_reason text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor_role text;
              trimmed text := nullif(btrim(coalesce(p_reason, ''), E' \\t\\r\\n'), '');
              change uuid;
            BEGIN
              IF p_category_id IS NULL THEN
                RAISE EXCEPTION 'choose a category' USING ERRCODE = '22023';
              END IF;
              actor_role := sla.staff_acts_as({$setters});
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only triage, the independent queue or a supervisor sets the category' USING ERRCODE = '42501';
              END IF;

              SELECT * INTO c FROM cases.cases WHERE id = c.id FOR UPDATE;
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              IF c.state IN ('resolved', 'closed') THEN
                RAISE EXCEPTION 'the category changes only on an open case' USING ERRCODE = '55000';
              END IF;
              IF c.category_id IS NOT DISTINCT FROM p_category_id THEN
                RAISE EXCEPTION 'the case has this category already' USING ERRCODE = '55000';
              END IF;
              IF c.category_id IS NOT NULL AND (trimmed IS NULL OR char_length(trimmed) NOT BETWEEN 10 AND 2000) THEN
                RAISE EXCEPTION 'changing the category needs a reason of 10 to 2000 characters' USING ERRCODE = '22023';
              END IF;
              IF trimmed IS NOT NULL AND char_length(trimmed) NOT BETWEEN 10 AND 2000 THEN
                RAISE EXCEPTION 'the reason has 10 to 2000 characters' USING ERRCODE = '22023';
              END IF;

              -- check_case_category refuses a category the citizen site does not offer.
              UPDATE cases.cases SET category_id = p_category_id WHERE id = c.id;
              INSERT INTO cases.category_changes (case_id, from_category_id, to_category_id, reason, changed_by, changed_role)
              VALUES (c.id, c.category_id, p_category_id, trimmed, access.current_staff_id(), actor_role)
              RETURNING id INTO change;

              PERFORM audit.append('staff', access.current_staff_id(), actor_role, 'case.category_set', c.id,
                'cases.category_changes:' || change::text,
                jsonb_build_object('from', c.category_id, 'to', p_category_id), p_source_ip);
              RETURN change;
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.set_case_category(uuid, uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.set_case_category(uuid, uuid, text, inet) TO gms_staff',

            'ALTER TABLE cases.category_changes ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.category_changes FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.category_changes FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON cases.category_changes TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.set_case_category(uuid, uuid, text, inet)',
            'DROP TRIGGER category_changes_tombstone ON cases.cases',
            'DROP FUNCTION cases.category_changes_tombstoned()',
            'DROP TABLE cases.category_changes',
            'DROP FUNCTION cases.guard_category_change()',
        ]);
    }
};
