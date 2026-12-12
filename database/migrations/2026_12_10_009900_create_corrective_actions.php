<?php

use App\Database\OwnerMigration;

/*
| Corrective actions, part b of screen C16 (issue #309; staff-console-map.md
| C16; screen-index.md C16 "corrective action tracked to completion";
| FM-082; F40; Q115). Module M05, Lane 1.
|
| - cases.corrective_actions: a fix an office must make for a root cause
|   (config.root_causes, issue #307). It has a title, what is to be done, a
|   responsible person in force who works for that office, a due date, and
|   a status: open, then done or dropped with an outcome. The office, the
|   root cause, the title and the text never change; nothing is deleted.
| - cases.corrective_action_cases: the cases an action answers. A case is
|   linked only while its current root cause is the action's, and a link is
|   never removed.
| - A supervisor or office head in force whose scope covers the office
|   opens, changes (owner, due date) and closes an action; the owner may
|   also link cases. Staff whose scope covers the office read its actions.
|   Each step is on the audit chain, without the texts.
| - What waits: counting closed actions per office (C18).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.corrective_actions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                office_id uuid NOT NULL REFERENCES directory.offices (id),
                root_cause_code text NOT NULL REFERENCES config.root_causes (code),
                title text NOT NULL CHECK (title = btrim(title) AND char_length(title) BETWEEN 5 AND 200),
                details text NOT NULL CHECK (char_length(btrim(details)) BETWEEN 10 AND 2000),
                owner_id uuid NOT NULL REFERENCES access.staff_users (id),
                due_on date NOT NULL,
                status text NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'done', 'dropped')),
                outcome text CHECK (char_length(btrim(outcome)) BETWEEN 10 AND 2000),
                opened_by uuid NOT NULL REFERENCES access.staff_users (id),
                opened_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                closed_by uuid REFERENCES access.staff_users (id),
                closed_at timestamptz,
                CONSTRAINT corrective_actions_closed_whole CHECK (
                    (status = 'open') = (closed_at IS NULL)
                    AND (closed_at IS NULL) = (closed_by IS NULL)
                    AND (closed_at IS NULL) = (outcome IS NULL))
            )
            SQL,
            "COMMENT ON TABLE cases.corrective_actions IS 'C16: a fix an office must make for a root cause, tracked to done or dropped with an outcome; the office, cause and texts never change, and nothing is deleted (Q115).'",
            'CREATE INDEX corrective_actions_office_idx ON cases.corrective_actions (office_id, status, due_on)',
            'CREATE INDEX corrective_actions_owner_idx ON cases.corrective_actions (owner_id) WHERE status = \'open\'',

            <<<'SQL'
            CREATE FUNCTION cases.guard_corrective_action() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' OR OLD.status <> 'open'
                 OR (NEW.id, NEW.office_id, NEW.root_cause_code, NEW.title, NEW.details, NEW.opened_by, NEW.opened_at)
                    IS DISTINCT FROM (OLD.id, OLD.office_id, OLD.root_cause_code, OLD.title, OLD.details, OLD.opened_by, OLD.opened_at) THEN
                RAISE EXCEPTION 'a corrective action keeps what it was opened with, and a closed one never changes' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard BEFORE UPDATE OR DELETE ON cases.corrective_actions FOR EACH ROW EXECUTE FUNCTION cases.guard_corrective_action()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON cases.corrective_actions FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',

            <<<'SQL'
            CREATE TABLE cases.corrective_action_cases (
                action_id uuid NOT NULL REFERENCES cases.corrective_actions (id),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                linked_by uuid NOT NULL REFERENCES access.staff_users (id),
                linked_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (action_id, case_id)
            )
            SQL,
            "COMMENT ON TABLE cases.corrective_action_cases IS 'C16: the cases a corrective action answers, each with the action''s root cause when linked; append-only (Q115).'",
            'CREATE INDEX corrective_action_cases_case_idx ON cases.corrective_action_cases (case_id)',
            'CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON cases.corrective_action_cases FOR EACH ROW EXECUTE FUNCTION audit.refuse_change()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON cases.corrective_action_cases FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',

            // Whether the signed-in person's scope covers an office (a regional scope covers every office).
            <<<'SQL'
            CREATE FUNCTION cases.staff_covers_office(p_office uuid) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1 FROM access.staff_scopes s
                WHERE s.staff_user_id = access.current_staff_id()
                  AND (s.office_id IS NULL OR s.office_id = p_office))
            $$
            SQL,
            "COMMENT ON FUNCTION cases.staff_covers_office(uuid) IS 'Whether the signed-in person''s scope covers an office; a regional scope covers every office (Q115).'",
            'REVOKE EXECUTE ON FUNCTION cases.staff_covers_office(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.staff_covers_office(uuid) TO gms_staff',

            'ALTER TABLE cases.corrective_actions ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.corrective_actions FORCE ROW LEVEL SECURITY',
            'CREATE POLICY office_covered ON cases.corrective_actions FOR SELECT TO gms_staff USING (cases.staff_covers_office(office_id))',
            'GRANT SELECT ON cases.corrective_actions TO gms_staff',
            'ALTER TABLE cases.corrective_action_cases ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.corrective_action_cases FORCE ROW LEVEL SECURITY',
            'CREATE POLICY both_visible ON cases.corrective_action_cases FOR SELECT TO gms_staff USING (
                EXISTS (SELECT 1 FROM cases.corrective_actions a WHERE a.id = action_id)
                AND EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON cases.corrective_action_cases TO gms_staff',

            // The supervisor or office head in force whose scope covers the office, else 42501.
            <<<'SQL'
            CREATE FUNCTION cases.corrective_action_manager(p_office uuid) RETURNS text
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r text := sla.staff_acts_as(ARRAY['supervisor', 'office_head']);
            BEGIN
              IF r IS NULL OR NOT cases.staff_covers_office(p_office) THEN
                RAISE EXCEPTION 'corrective actions are managed by a supervisor or office head of that office' USING ERRCODE = '42501';
              END IF;
              RETURN r;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.corrective_action_manager(uuid) FROM PUBLIC',

            // The owner is active staff, with a staff role in force, whose scope covers the office.
            <<<'SQL'
            CREATE FUNCTION cases.corrective_owner_ok(p_owner uuid, p_office uuid) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1 FROM access.staff_users u
                WHERE u.id = p_owner AND u.status = 'active'
                  AND EXISTS (SELECT 1 FROM access.role_assignments a
                              WHERE a.staff_user_id = u.id AND now() <@ tstzrange(a.valid_from, a.valid_to))
                  AND EXISTS (SELECT 1 FROM access.staff_scopes s
                              WHERE s.staff_user_id = u.id AND (s.office_id IS NULL OR s.office_id = p_office)))
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.corrective_owner_ok(uuid, uuid) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION cases.open_corrective_action(p_office uuid, p_code text, p_title text, p_details text,
                                                         p_owner uuid, p_due_on date, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text;
              action uuid;
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM directory.offices o WHERE o.id = p_office AND o.active) THEN
                RAISE EXCEPTION 'no such office' USING ERRCODE = 'P0002';
              END IF;
              actor_role := cases.corrective_action_manager(p_office);
              IF NOT EXISTS (SELECT 1 FROM config.root_causes r WHERE r.code = p_code AND r.active) THEN
                RAISE EXCEPTION 'not an active root cause' USING ERRCODE = '22023';
              END IF;
              IF NOT cases.corrective_owner_ok(p_owner, p_office) THEN
                RAISE EXCEPTION 'the owner must be active staff who work for that office' USING ERRCODE = '22023';
              END IF;
              IF p_due_on IS NULL OR p_due_on < sla.local_today() THEN
                RAISE EXCEPTION 'the due date cannot be in the past' USING ERRCODE = '22023';
              END IF;

              INSERT INTO cases.corrective_actions (office_id, root_cause_code, title, details, owner_id, due_on, opened_by)
              VALUES (p_office, p_code, btrim(p_title), btrim(p_details, E' \t\r\n'), p_owner, p_due_on, actor)
              RETURNING id INTO action;

              PERFORM audit.append('staff', actor, actor_role, 'corrective_action.opened', NULL, 'cases.corrective_actions:' || action::text,
                jsonb_build_object('office_id', p_office, 'root_cause', p_code, 'owner_id', p_owner, 'due_on', p_due_on), p_source_ip);
              RETURN action;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.open_corrective_action(uuid, text, text, text, uuid, date, inet) IS 'C16: a supervisor or office head of the office opens a corrective action for an active root cause, with an owner who works there and a due date (Q115).'",
            'REVOKE EXECUTE ON FUNCTION cases.open_corrective_action(uuid, text, text, text, uuid, date, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.open_corrective_action(uuid, text, text, text, uuid, date, inet) TO gms_staff',

            // A row the person may act on: P0002 when it does not exist or they cannot see it.
            <<<'SQL'
            CREATE FUNCTION cases.corrective_action_for_update(p_action uuid) RETURNS cases.corrective_actions
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              a cases.corrective_actions;
            BEGIN
              SELECT * INTO a FROM cases.corrective_actions x WHERE x.id = p_action FOR UPDATE;
              IF NOT FOUND OR NOT cases.staff_covers_office(a.office_id) THEN
                RAISE EXCEPTION 'no such corrective action' USING ERRCODE = 'P0002';
              END IF;
              RETURN a;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.corrective_action_for_update(uuid) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION cases.change_corrective_action(p_action uuid, p_owner uuid, p_due_on date, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              a cases.corrective_actions := cases.corrective_action_for_update(p_action);
              actor_role text := cases.corrective_action_manager(a.office_id);
              changes jsonb := '{}';
            BEGIN
              IF a.status <> 'open' THEN
                RAISE EXCEPTION 'the corrective action is closed' USING ERRCODE = '55000';
              END IF;
              IF p_owner IS NOT NULL AND p_owner <> a.owner_id THEN
                IF NOT cases.corrective_owner_ok(p_owner, a.office_id) THEN
                  RAISE EXCEPTION 'the owner must be active staff who work for that office' USING ERRCODE = '22023';
                END IF;
                changes := changes || jsonb_build_object('owner_id', jsonb_build_array(a.owner_id, p_owner));
              END IF;
              IF p_due_on IS NOT NULL AND p_due_on <> a.due_on THEN
                IF p_due_on < sla.local_today() THEN
                  RAISE EXCEPTION 'the due date cannot be in the past' USING ERRCODE = '22023';
                END IF;
                changes := changes || jsonb_build_object('due_on', jsonb_build_array(a.due_on, p_due_on));
              END IF;
              IF changes = '{}' THEN
                RAISE EXCEPTION 'nothing to change' USING ERRCODE = '22023';
              END IF;

              UPDATE cases.corrective_actions
              SET owner_id = coalesce(p_owner, owner_id), due_on = coalesce(p_due_on, due_on)
              WHERE id = p_action;

              PERFORM audit.append('staff', actor, actor_role, 'corrective_action.changed', NULL, 'cases.corrective_actions:' || p_action::text,
                jsonb_build_object('changes', changes), p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.change_corrective_action(uuid, uuid, date, inet) IS 'C16: a supervisor or office head of the office gives an open action another owner who works there, or another due date not in the past (Q115).'",
            'REVOKE EXECUTE ON FUNCTION cases.change_corrective_action(uuid, uuid, date, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.change_corrective_action(uuid, uuid, date, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.link_corrective_action_case(p_action uuid, p_case uuid, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              a cases.corrective_actions := cases.corrective_action_for_update(p_action);
              actor_role text;
              c cases.cases;
            BEGIN
              IF sla.staff_acts_as(ARRAY['supervisor', 'office_head']) IS NULL
                 AND a.owner_id = actor AND cases.corrective_owner_ok(actor, a.office_id) THEN
                actor_role := 'owner';
              ELSE
                actor_role := cases.corrective_action_manager(a.office_id);
              END IF;
              IF a.status <> 'open' THEN
                RAISE EXCEPTION 'the corrective action is closed' USING ERRCODE = '55000';
              END IF;

              SELECT * INTO c FROM cases.cases x WHERE x.id = p_case;
              IF NOT FOUND OR c.tombstoned_at IS NOT NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              IF (SELECT t.code FROM cases.root_cause_tags t WHERE t.case_id = p_case
                  ORDER BY t.tagged_at DESC, t.id DESC LIMIT 1) IS DISTINCT FROM a.root_cause_code THEN
                RAISE EXCEPTION 'the case does not have this root cause' USING ERRCODE = '55000';
              END IF;
              IF EXISTS (SELECT 1 FROM cases.corrective_action_cases l WHERE l.action_id = p_action AND l.case_id = p_case) THEN
                RAISE EXCEPTION 'the case is already linked' USING ERRCODE = '55000';
              END IF;

              INSERT INTO cases.corrective_action_cases (action_id, case_id, linked_by) VALUES (p_action, p_case, actor);

              PERFORM audit.append('staff', actor, actor_role, 'corrective_action.case_linked', p_case, 'cases.corrective_actions:' || p_action::text,
                '{}'::jsonb, p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.link_corrective_action_case(uuid, uuid, inet) IS 'C16: the owner, or a supervisor or office head of the office, links a case they see whose current root cause is the action''s (Q115).'",
            'REVOKE EXECUTE ON FUNCTION cases.link_corrective_action_case(uuid, uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.link_corrective_action_case(uuid, uuid, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.close_corrective_action(p_action uuid, p_status text, p_outcome text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              a cases.corrective_actions := cases.corrective_action_for_update(p_action);
              actor_role text := cases.corrective_action_manager(a.office_id);
            BEGIN
              IF p_status IS NULL OR p_status NOT IN ('done', 'dropped') THEN
                RAISE EXCEPTION 'an action closes as done or dropped' USING ERRCODE = '22023';
              END IF;
              IF a.status <> 'open' THEN
                RAISE EXCEPTION 'the corrective action is closed' USING ERRCODE = '55000';
              END IF;

              UPDATE cases.corrective_actions
              SET status = p_status, outcome = btrim(p_outcome, E' \t\r\n'), closed_by = actor, closed_at = clock_timestamp()
              WHERE id = p_action;

              PERFORM audit.append('staff', actor, actor_role, 'corrective_action.closed', NULL, 'cases.corrective_actions:' || p_action::text,
                jsonb_build_object('status', p_status, 'late', sla.local_today() > a.due_on), p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.close_corrective_action(uuid, text, text, inet) IS 'C16: a supervisor or office head of the office closes an open action as done or dropped, with an outcome (Q115).'",
            'REVOKE EXECUTE ON FUNCTION cases.close_corrective_action(uuid, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.close_corrective_action(uuid, text, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.close_corrective_action(uuid, text, text, inet)',
            'DROP FUNCTION cases.link_corrective_action_case(uuid, uuid, inet)',
            'DROP FUNCTION cases.change_corrective_action(uuid, uuid, date, inet)',
            'DROP FUNCTION cases.corrective_action_for_update(uuid)',
            'DROP FUNCTION cases.open_corrective_action(uuid, text, text, text, uuid, date, inet)',
            'DROP FUNCTION cases.corrective_owner_ok(uuid, uuid)',
            'DROP FUNCTION cases.corrective_action_manager(uuid)',
            'DROP TABLE cases.corrective_action_cases',
            'DROP TABLE cases.corrective_actions',
            'DROP FUNCTION cases.staff_covers_office(uuid)',
            'DROP FUNCTION cases.guard_corrective_action()',
        ]);
    }
};
