<?php

use App\Database\OwnerMigration;

/*
| Conflict-of-interest declarations about an official (issue #228;
| domain-model.md §5 rules 1, 3 and 5; data-model.md §3.1;
| staff-console-map.md C11; Q77; Q82). Module M3, Lane 1.
|
| - cases.conflict_declarations now names a case or an official, never
|   both. One open declaration per person and official.
| - cases.refresh_exclusions(case) now also derives the case's
|   'declaration' exclusions: everyone with an open declaration on the
|   case, and everyone with an open declaration about an official the
|   case names as a reported party. So a declaration about an official
|   reaches every case naming them, now and later, and stops when the
|   party is removed or the declaration cleared. A person with both
|   kinds keeps the exclusion until both are gone.
| - cases.declare_conflict_about_official(official, reason, ip), for
|   gms_staff: any member of staff, about any official in the directory.
|   It does not say whether any case names the official.
| - cases.clear_conflict(declaration, reason, ip) now clears both kinds.
|   A declaration about an official is cleared by a supervisor in force
|   whose scope covers the official's office (cases.staff_covers_official),
|   with a step-up for conflict.clear that names no case.
| - Supervisors read, through RLS, the declarations about the officials
|   their scope covers.
| - A declaration about an official is audited without a case and
|   without the reason.
| - Both functions lock the official's row; adding a party takes a key
|   share on it, so a declaration and a new party never miss each other.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            ALTER TABLE cases.conflict_declarations
              ALTER COLUMN case_id DROP NOT NULL,
              ADD COLUMN official_id uuid REFERENCES directory.officials (id),
              ADD CONSTRAINT conflict_declarations_one_subject CHECK ((case_id IS NULL) <> (official_id IS NULL))
            SQL,
            "COMMENT ON TABLE cases.conflict_declarations IS 'Conflicts of interest declared by staff on a case or about an official (domain-model.md §5 rules 1 and 5; Q77; Q82). Never deleted; cleared once, by a supervisor other than the declarer.'",
            'CREATE UNIQUE INDEX conflict_declarations_one_open_official ON cases.conflict_declarations (official_id, staff_id) WHERE cleared_at IS NULL AND official_id IS NOT NULL',

            // Never deleted; cleared once, and nothing else changes.
            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.guard_conflict_declaration() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'conflict declarations are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.official_id, NEW.staff_id, NEW.reason, NEW.declared_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.official_id, OLD.staff_id, OLD.reason, OLD.declared_at)
                 OR OLD.cleared_at IS NOT NULL THEN
                RAISE EXCEPTION 'a conflict declaration is only cleared, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,

            // Whether the person's scope covers the official's office (a regional scope covers every office).
            <<<'SQL'
            CREATE FUNCTION cases.staff_covers_official(p_official_id uuid) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1 FROM access.staff_scopes s
                WHERE s.staff_user_id = access.current_staff_id()
                  AND (s.office_id IS NULL OR s.office_id = (
                    SELECT u.office_id FROM directory.officials o
                    JOIN directory.positions pos ON pos.id = o.position_id
                    JOIN directory.units u ON u.id = pos.unit_id
                    WHERE o.id = p_official_id)))
            $$
            SQL,
            "COMMENT ON FUNCTION cases.staff_covers_official(uuid) IS 'Whether the signed-in person''s scope covers the office of an official (Q82).'",
            'REVOKE EXECUTE ON FUNCTION cases.staff_covers_official(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.staff_covers_official(uuid) TO gms_staff',

            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.refresh_exclusions(p_case_id uuid) RETURNS void
            LANGUAGE sql
            SET search_path = pg_catalog, pg_temp
            AS $$
              WITH derived AS (
                SELECT DISTINCT o.staff_user_id AS staff_id, 'reported_official' AS source
                FROM cases.case_parties p
                JOIN directory.officials o ON o.id = p.official_id
                WHERE p.case_id = p_case_id AND p.removed_at IS NULL AND o.staff_user_id IS NOT NULL
                UNION
                SELECT DISTINCT m.staff_user_id, 'line_manager'
                FROM cases.case_parties p
                JOIN directory.officials o ON o.id = p.official_id
                JOIN directory.positions pos ON pos.id = o.position_id
                JOIN directory.officials m ON m.position_id = pos.parent_position_id
                WHERE p.case_id = p_case_id AND p.removed_at IS NULL AND m.staff_user_id IS NOT NULL
                UNION
                SELECT DISTINCT d.staff_id, 'declaration'
                FROM cases.conflict_declarations d
                WHERE d.case_id = p_case_id AND d.cleared_at IS NULL
                UNION
                SELECT DISTINCT d.staff_id, 'declaration'
                FROM cases.case_parties p
                JOIN cases.conflict_declarations d ON d.official_id = p.official_id
                WHERE p.case_id = p_case_id AND p.removed_at IS NULL AND d.cleared_at IS NULL
              ),
              gone AS (
                DELETE FROM cases.case_exclusions e
                WHERE e.case_id = p_case_id AND e.source IN ('reported_official', 'line_manager', 'declaration')
                  AND NOT EXISTS (SELECT 1 FROM derived d WHERE d.staff_id = e.staff_id AND d.source = e.source)
              )
              INSERT INTO cases.case_exclusions (case_id, staff_id, source)
              SELECT p_case_id, d.staff_id, d.source FROM derived d
              ON CONFLICT (case_id, staff_id, source) DO NOTHING
            $$
            SQL,
            "COMMENT ON FUNCTION cases.refresh_exclusions(uuid) IS 'Derives the reported_official, line_manager and declaration exclusions of a case (domain-model.md §5; Q35; Q81; Q82). Leaves manual rows alone.'",

            <<<'SQL'
            CREATE FUNCTION cases.declare_conflict_about_official(p_official_id uuid, p_reason text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              declaration uuid;
            BEGIN
              IF staff IS NULL THEN
                RAISE EXCEPTION 'only staff declare a conflict' USING ERRCODE = 'insufficient_privilege';
              END IF;
              PERFORM 1 FROM directory.officials WHERE id = p_official_id FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such official' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \t\r\n')) NOT BETWEEN 1 AND 1000 THEN
                RAISE EXCEPTION 'a declaration gives a reason of 1 to 1000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF EXISTS (SELECT 1 FROM cases.conflict_declarations
                         WHERE official_id = p_official_id AND staff_id = staff AND cleared_at IS NULL) THEN
                RAISE EXCEPTION 'you already have an open declaration about this official' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              INSERT INTO cases.conflict_declarations (official_id, staff_id, reason)
              VALUES (p_official_id, staff, btrim(p_reason, E' \t\r\n'))
              RETURNING id INTO declaration;
              PERFORM cases.refresh_exclusions(x.case_id)
                FROM (SELECT DISTINCT case_id FROM cases.case_parties
                      WHERE official_id = p_official_id AND removed_at IS NULL) x;

              PERFORM audit.append('staff', staff, NULL, 'conflict.declared', NULL,
                'cases.conflict_declarations:' || declaration::text, '{}'::jsonb, p_source_ip);
              RETURN declaration;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.declare_conflict_about_official(uuid, text, inet) IS 'Any member of staff declares a conflict about an official; they are excluded at once from every case naming that official (domain-model.md §5 rules 1 and 5; Q82).'",
            'REVOKE EXECUTE ON FUNCTION cases.declare_conflict_about_official(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.declare_conflict_about_official(uuid, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.clear_conflict(p_declaration_id uuid, p_reason text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              d cases.conflict_declarations;
              c cases.cases;
              staff uuid := access.current_staff_id();
            BEGIN
              SELECT * INTO d FROM cases.conflict_declarations WHERE id = p_declaration_id FOR UPDATE;
              IF d.official_id IS NOT NULL THEN
                PERFORM 1 FROM directory.officials WHERE id = d.official_id FOR UPDATE;
              END IF;
              SELECT * INTO c FROM cases.cases WHERE id = d.case_id;
              IF d.id IS NULL OR staff IS NULL
                 OR (d.case_id IS NOT NULL AND NOT cases.staff_can_see(c))
                 OR (d.official_id IS NOT NULL AND NOT cases.staff_covers_official(d.official_id)) THEN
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
              PERFORM access.use_step_up('conflict.clear', d.case_id);

              UPDATE cases.conflict_declarations
                 SET cleared_by = staff, cleared_at = clock_timestamp(), clear_reason = btrim(p_reason, E' \t\r\n')
               WHERE id = d.id;
              IF d.case_id IS NOT NULL THEN
                PERFORM cases.refresh_exclusions(d.case_id);
              ELSE
                PERFORM cases.refresh_exclusions(x.case_id)
                  FROM (SELECT DISTINCT case_id FROM cases.case_parties
                        WHERE official_id = d.official_id AND removed_at IS NULL) x;
              END IF;

              PERFORM audit.append('staff', staff, 'supervisor', 'conflict.cleared', d.case_id,
                'cases.conflict_declarations:' || d.id::text, '{}'::jsonb, p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.clear_conflict(uuid, text, inet) IS 'A supervisor other than the declarer, who sees the case or covers the official''s office, with a step-up for conflict.clear (staff-console-map.md C11; Q77; Q82).'",

            <<<'SQL'
            CREATE POLICY official_in_scope ON cases.conflict_declarations FOR SELECT TO gms_staff
                USING (official_id IS NOT NULL
                       AND sla.staff_acts_as(ARRAY['supervisor']) IS NOT NULL
                       AND cases.staff_covers_official(official_id))
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP POLICY official_in_scope ON cases.conflict_declarations',
            'DROP FUNCTION cases.declare_conflict_about_official(uuid, text, inet)',

            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.clear_conflict(p_declaration_id uuid, p_reason text, p_source_ip inet) RETURNS void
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

            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.refresh_exclusions(p_case_id uuid) RETURNS void
            LANGUAGE sql
            SET search_path = pg_catalog, pg_temp
            AS $$
              WITH derived AS (
                SELECT DISTINCT o.staff_user_id AS staff_id, 'reported_official' AS source
                FROM cases.case_parties p
                JOIN directory.officials o ON o.id = p.official_id
                WHERE p.case_id = p_case_id AND p.removed_at IS NULL AND o.staff_user_id IS NOT NULL
                UNION
                SELECT DISTINCT m.staff_user_id, 'line_manager'
                FROM cases.case_parties p
                JOIN directory.officials o ON o.id = p.official_id
                JOIN directory.positions pos ON pos.id = o.position_id
                JOIN directory.officials m ON m.position_id = pos.parent_position_id
                WHERE p.case_id = p_case_id AND p.removed_at IS NULL AND m.staff_user_id IS NOT NULL
              ),
              gone AS (
                DELETE FROM cases.case_exclusions e
                WHERE e.case_id = p_case_id AND e.source IN ('reported_official', 'line_manager')
                  AND NOT EXISTS (SELECT 1 FROM derived d WHERE d.staff_id = e.staff_id AND d.source = e.source)
              )
              INSERT INTO cases.case_exclusions (case_id, staff_id, source)
              SELECT p_case_id, d.staff_id, d.source FROM derived d
              ON CONFLICT (case_id, staff_id, source) DO NOTHING
            $$
            SQL,
            "COMMENT ON FUNCTION cases.refresh_exclusions(uuid) IS 'Derives the reported_official and line_manager exclusions of a case (domain-model.md §5; Q35; Q81). Leaves declaration and manual rows alone.'",

            // Only declarations on a case stay; their exclusions are kept.
            <<<'SQL'
            DELETE FROM cases.case_exclusions e
            WHERE e.source = 'declaration'
              AND NOT EXISTS (SELECT 1 FROM cases.conflict_declarations d
                              WHERE d.case_id = e.case_id AND d.staff_id = e.staff_id AND d.cleared_at IS NULL)
            SQL,
            'DROP TRIGGER guard_conflict_declaration ON cases.conflict_declarations',
            'DELETE FROM cases.conflict_declarations WHERE official_id IS NOT NULL',
            'DROP INDEX cases.conflict_declarations_one_open_official',
            <<<'SQL'
            ALTER TABLE cases.conflict_declarations
              DROP CONSTRAINT conflict_declarations_one_subject,
              DROP COLUMN official_id,
              ALTER COLUMN case_id SET NOT NULL
            SQL,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.guard_conflict_declaration() RETURNS trigger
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
            "COMMENT ON TABLE cases.conflict_declarations IS 'Conflicts of interest declared by staff on a case (domain-model.md §5 rule 5; Q77). Never deleted; cleared once, by a supervisor other than the declarer.'",
            'DROP FUNCTION cases.staff_covers_official(uuid)',
        ]);
    }
};
