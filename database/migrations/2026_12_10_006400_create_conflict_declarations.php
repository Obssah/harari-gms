<?php

use App\Database\OwnerMigration;

/*
| Conflict-of-interest declarations on a case (issue #218;
| domain-model.md §5 rule 5; data-model.md §3.1;
| staff-console-map.md C11; Q77). Module M3, Lane 1.
|
| - cases.conflict_declarations: a member of staff declares a conflict on
|   a case, with a reason. One open declaration per person and case. A
|   declaration is never deleted; it is cleared once, by someone else.
| - cases.declare_conflict(case, reason, ip), for gms_staff: anyone who
|   can see the case declares. The declaration and a case_exclusions row
|   (source 'declaration') are written together, so the person loses
|   sight of the case at once (domain-model.md §5 rule 5).
| - cases.clear_conflict(declaration, reason, ip), for gms_staff: a
|   supervisor in force, who can see the case, with a step-up for
|   conflict.clear on it. It removes the exclusion row. The declarer
|   cannot clear their own: they no longer see the case, and the table
|   refuses it.
| - Staff read, through RLS, their own declarations, and as supervisors
|   the declarations on the cases they can see.
| - Both are audited on the case, without the reasons.
| - Declarations about an official (rather than a case) wait for the
|   reported parties of a case (Q77).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.conflict_declarations (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                staff_id uuid NOT NULL REFERENCES access.staff_users (id),
                reason text NOT NULL CHECK (char_length(btrim(reason, E' \t\r\n')) BETWEEN 1 AND 1000),
                declared_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                cleared_by uuid REFERENCES access.staff_users (id),
                cleared_at timestamptz,
                clear_reason text CHECK (char_length(btrim(clear_reason, E' \t\r\n')) BETWEEN 1 AND 1000),
                CONSTRAINT conflict_declarations_cleared CHECK (
                  (cleared_by IS NULL) = (cleared_at IS NULL) AND (cleared_at IS NULL) = (clear_reason IS NULL)),
                CONSTRAINT conflict_declarations_cleared_by_another CHECK (cleared_by <> staff_id),
                CONSTRAINT conflict_declarations_cleared_after CHECK (cleared_at IS NULL OR cleared_at >= declared_at)
            )
            SQL,
            "COMMENT ON TABLE cases.conflict_declarations IS 'Conflicts of interest declared by staff on a case (domain-model.md §5 rule 5; Q77). Never deleted; cleared once, by a supervisor other than the declarer.'",
            'CREATE UNIQUE INDEX conflict_declarations_one_open ON cases.conflict_declarations (case_id, staff_id) WHERE cleared_at IS NULL',
            'CREATE INDEX conflict_declarations_staff_idx ON cases.conflict_declarations (staff_id)',

            // Never deleted; cleared once, and nothing else changes.
            <<<'SQL'
            CREATE FUNCTION cases.guard_conflict_declaration() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'conflict declarations are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.staff_id, NEW.reason, NEW.declared_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.staff_id, OLD.reason, OLD.declared_at)
                 OR OLD.cleared_at IS NOT NULL THEN
                RAISE EXCEPTION 'a conflict declaration is only cleared, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_conflict_declaration BEFORE UPDATE OR DELETE ON cases.conflict_declarations FOR EACH ROW EXECUTE FUNCTION cases.guard_conflict_declaration()',

            <<<'SQL'
            CREATE FUNCTION cases.declare_conflict(p_case_id uuid, p_reason text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              staff uuid := access.current_staff_id();
              declaration uuid;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \t\r\n')) NOT BETWEEN 1 AND 1000 THEN
                RAISE EXCEPTION 'a declaration gives a reason of 1 to 1000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              INSERT INTO cases.conflict_declarations (case_id, staff_id, reason)
              VALUES (c.id, staff, btrim(p_reason, E' \t\r\n'))
              RETURNING id INTO declaration;
              INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (c.id, staff, 'declaration');

              PERFORM audit.append('staff', staff, NULL, 'conflict.declared', c.id,
                'cases.conflict_declarations:' || declaration::text, '{}'::jsonb, p_source_ip);
              RETURN declaration;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.declare_conflict(uuid, text, inet) IS 'Anyone who sees the case declares; they are excluded from it at once (domain-model.md §5 rule 5; Q77).'",
            'REVOKE EXECUTE ON FUNCTION cases.declare_conflict(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.declare_conflict(uuid, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.clear_conflict(p_declaration_id uuid, p_reason text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              d cases.conflict_declarations;
              c cases.cases;
              staff uuid := access.current_staff_id();
            BEGIN
              SELECT * INTO d FROM cases.conflict_declarations WHERE id = p_declaration_id FOR UPDATE;
              SELECT * INTO c FROM cases.cases WHERE id = d.case_id;
              IF d.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such declaration' USING ERRCODE = 'no_data_found';
              END IF;
              IF sla.staff_acts_as(ARRAY['supervisor']) IS NULL THEN
                RAISE EXCEPTION 'only a supervisor clears a conflict declaration' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF d.cleared_at IS NOT NULL THEN
                RAISE EXCEPTION 'this declaration is already cleared' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \t\r\n')) NOT BETWEEN 1 AND 1000 THEN
                RAISE EXCEPTION 'clearing gives a reason of 1 to 1000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              PERFORM access.use_step_up('conflict.clear', c.id);

              UPDATE cases.conflict_declarations
                 SET cleared_by = staff, cleared_at = clock_timestamp(), clear_reason = btrim(p_reason, E' \t\r\n')
               WHERE id = d.id;
              DELETE FROM cases.case_exclusions WHERE case_id = c.id AND staff_id = d.staff_id AND source = 'declaration';

              PERFORM audit.append('staff', staff, 'supervisor', 'conflict.cleared', c.id,
                'cases.conflict_declarations:' || d.id::text, '{}'::jsonb, p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.clear_conflict(uuid, text, inet) IS 'A supervisor other than the declarer, with a step-up for conflict.clear (staff-console-map.md C11; Q77).'",
            'REVOKE EXECUTE ON FUNCTION cases.clear_conflict(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.clear_conflict(uuid, text, inet) TO gms_staff',

            'ALTER TABLE cases.conflict_declarations ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.conflict_declarations FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE POLICY own_or_supervised ON cases.conflict_declarations FOR SELECT TO gms_staff
                USING (staff_id = access.current_staff_id()
                       OR (sla.staff_acts_as(ARRAY['supervisor']) IS NOT NULL
                           AND EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = conflict_declarations.case_id)))
            SQL,
            'GRANT SELECT ON cases.conflict_declarations TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        // Only declare_conflict writes 'declaration' exclusions.
        $this->run([
            "DELETE FROM cases.case_exclusions WHERE source = 'declaration'",
            'DROP FUNCTION cases.clear_conflict(uuid, text, inet)',
            'DROP FUNCTION cases.declare_conflict(uuid, text, inet)',
            'DROP TABLE cases.conflict_declarations',
            'DROP FUNCTION cases.guard_conflict_declaration()',
        ]);
    }
};
