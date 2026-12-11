<?php

use App\Database\OwnerMigration;

/*
| Linked cases (issue #220; staff-console-map.md C08 LinkCases;
| data-model.md §3.1 cases.case_links; Q78). Module M3, Lane 1.
|
| - cases.case_links, of kind link only: a merge is already
|   cases.primary_case_id (T21), and a split waits for SplitCase (v1.1).
|   A link has no direction. One open link per pair of cases. Never
|   deleted; removed once, with a reason.
| - cases.link_cases(case, other, reason, ip) and
|   cases.unlink_cases(link, reason, ip), for gms_staff: a supervisor in
|   force who can see both cases. A tombstoned case is not linked.
|   Audited on both cases, without the reason.
| - Staff read a link only when they can see both of its cases, so a link
|   never shows that a case hidden from them exists.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.case_links (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                linked_case_id uuid NOT NULL REFERENCES cases.cases (id),
                kind text NOT NULL DEFAULT 'link' CHECK (kind IN ('link')),
                reason text NOT NULL CHECK (char_length(btrim(reason, E' \t\r\n')) BETWEEN 1 AND 1000),
                created_by uuid NOT NULL REFERENCES access.staff_users (id),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                removed_by uuid REFERENCES access.staff_users (id),
                removed_at timestamptz,
                remove_reason text CHECK (char_length(btrim(remove_reason, E' \t\r\n')) BETWEEN 1 AND 1000),
                CONSTRAINT case_links_not_to_itself CHECK (case_id <> linked_case_id),
                CONSTRAINT case_links_removed CHECK (
                  (removed_by IS NULL) = (removed_at IS NULL) AND (removed_at IS NULL) = (remove_reason IS NULL)),
                CONSTRAINT case_links_removed_after CHECK (removed_at IS NULL OR removed_at >= created_at)
            )
            SQL,
            "COMMENT ON TABLE cases.case_links IS 'Related cases, linked by a supervisor (staff-console-map.md C08; Q78). No direction; never deleted; removed once.'",
            'CREATE UNIQUE INDEX case_links_one_open ON cases.case_links (least(case_id, linked_case_id), greatest(case_id, linked_case_id)) WHERE removed_at IS NULL',
            'CREATE INDEX case_links_case_idx ON cases.case_links (case_id)',
            'CREATE INDEX case_links_linked_case_idx ON cases.case_links (linked_case_id)',

            // Never deleted; removed once, and nothing else changes.
            <<<'SQL'
            CREATE FUNCTION cases.guard_case_link() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'case links are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.linked_case_id, NEW.kind, NEW.reason, NEW.created_by, NEW.created_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.linked_case_id, OLD.kind, OLD.reason, OLD.created_by, OLD.created_at)
                 OR OLD.removed_at IS NOT NULL THEN
                RAISE EXCEPTION 'a case link is only removed, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_case_link BEFORE UPDATE OR DELETE ON cases.case_links FOR EACH ROW EXECUTE FUNCTION cases.guard_case_link()',

            <<<'SQL'
            CREATE FUNCTION cases.link_cases(p_case_id uuid, p_other_id uuid, p_reason text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              a cases.cases;
              b cases.cases;
              staff uuid := access.current_staff_id();
              link uuid;
            BEGIN
              SELECT * INTO a FROM cases.cases WHERE id = p_case_id;
              SELECT * INTO b FROM cases.cases WHERE id = p_other_id;
              IF a.id IS NULL OR b.id IS NULL OR staff IS NULL
                 OR NOT cases.staff_can_see(a) OR NOT cases.staff_can_see(b)
                 OR a.tombstoned_at IS NOT NULL OR b.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF sla.staff_acts_as(ARRAY['supervisor']) IS NULL THEN
                RAISE EXCEPTION 'only a supervisor links cases' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF a.id = b.id THEN
                RAISE EXCEPTION 'a case is not linked to itself' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \t\r\n')) NOT BETWEEN 1 AND 1000 THEN
                RAISE EXCEPTION 'a link gives a reason of 1 to 1000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF EXISTS (SELECT 1 FROM cases.case_links l
                         WHERE l.removed_at IS NULL
                           AND least(l.case_id, l.linked_case_id) = least(a.id, b.id)
                           AND greatest(l.case_id, l.linked_case_id) = greatest(a.id, b.id)) THEN
                RAISE EXCEPTION 'these cases are already linked' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              INSERT INTO cases.case_links (case_id, linked_case_id, reason, created_by)
              VALUES (a.id, b.id, btrim(p_reason, E' \t\r\n'), staff)
              RETURNING id INTO link;

              PERFORM audit.append('staff', staff, 'supervisor', 'case.linked', a.id, 'cases.case_links:' || link::text, '{}'::jsonb, p_source_ip);
              PERFORM audit.append('staff', staff, 'supervisor', 'case.linked', b.id, 'cases.case_links:' || link::text, '{}'::jsonb, p_source_ip);
              RETURN link;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.link_cases(uuid, uuid, text, inet) IS 'A supervisor who sees both cases (staff-console-map.md C08; Q78).'",
            'REVOKE EXECUTE ON FUNCTION cases.link_cases(uuid, uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.link_cases(uuid, uuid, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.unlink_cases(p_link_id uuid, p_reason text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              l cases.case_links;
              a cases.cases;
              b cases.cases;
              staff uuid := access.current_staff_id();
            BEGIN
              SELECT * INTO l FROM cases.case_links WHERE id = p_link_id FOR UPDATE;
              SELECT * INTO a FROM cases.cases WHERE id = l.case_id;
              SELECT * INTO b FROM cases.cases WHERE id = l.linked_case_id;
              IF l.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(a) OR NOT cases.staff_can_see(b) THEN
                RAISE EXCEPTION 'no such link' USING ERRCODE = 'no_data_found';
              END IF;
              IF sla.staff_acts_as(ARRAY['supervisor']) IS NULL THEN
                RAISE EXCEPTION 'only a supervisor removes a link' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF l.removed_at IS NOT NULL THEN
                RAISE EXCEPTION 'this link is already removed' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \t\r\n')) NOT BETWEEN 1 AND 1000 THEN
                RAISE EXCEPTION 'removing a link gives a reason of 1 to 1000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              UPDATE cases.case_links
                 SET removed_by = staff, removed_at = clock_timestamp(), remove_reason = btrim(p_reason, E' \t\r\n')
               WHERE id = l.id;

              PERFORM audit.append('staff', staff, 'supervisor', 'case.unlinked', a.id, 'cases.case_links:' || l.id::text, '{}'::jsonb, p_source_ip);
              PERFORM audit.append('staff', staff, 'supervisor', 'case.unlinked', b.id, 'cases.case_links:' || l.id::text, '{}'::jsonb, p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.unlink_cases(uuid, text, inet) IS 'A supervisor who sees both cases, with a reason (staff-console-map.md C08; Q78).'",
            'REVOKE EXECUTE ON FUNCTION cases.unlink_cases(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.unlink_cases(uuid, text, inet) TO gms_staff',

            'ALTER TABLE cases.case_links ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.case_links FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE POLICY both_visible ON cases.case_links FOR SELECT TO gms_staff
                USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_links.case_id)
                       AND EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_links.linked_case_id))
            SQL,
            'GRANT SELECT ON cases.case_links TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.unlink_cases(uuid, text, inet)',
            'DROP FUNCTION cases.link_cases(uuid, uuid, text, inet)',
            'DROP TABLE cases.case_links',
            'DROP FUNCTION cases.guard_case_link()',
        ]);
    }
};
