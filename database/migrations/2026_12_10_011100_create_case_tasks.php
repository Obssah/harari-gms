<?php

use App\Database\OwnerMigration;

/*
| Case tasks, hearings and field visits, part a (issue #335; screen-index.md
| C05e; data-model.md §3.1 cases.tasks; domain-model.md §1 S4; Q128).
| Module M3, Lane 1.
|
| - cases.tasks: a piece of work on a case, for one person who handles it,
|   due on a day (Addis Ababa): a task, a hearing (with its start time and
|   place) or a field visit (with its place). Open, then done (a hearing or
|   a field visit says what came of it) or cancelled (with a reason). The
|   case, kind, assignee, dates and creator never change; to move a
|   hearing, cancel it and add a new one. Never deleted. The texts are
|   cleared when the case is tombstoned, as for internal notes.
| - cases.add_case_task(case, kind, title, assignee, due_on, starts_at,
|   place, ip): someone who handles cases and sees the case adds a task
|   while the case is being worked on (assigned to appeal, not resolved or
|   closed), for an active colleague who handles cases and sees the case
|   too, due today or later.
| - cases.complete_case_task(task, outcome, ip): the assignee, or a
|   supervisor or office head who sees the case.
| - cases.cancel_case_task(task, reason, ip): whoever added it, or a
|   supervisor or office head who sees the case.
| - Staff read tasks through RLS, on the cases they can see. Each step is
|   on the audit chain, with no text. The citizen sees nothing of them yet.
| - What waits (Q128): help from another office (FM-042), hearing notices
|   to the citizen, and task reminders in the notification centre.
*/

return new class extends OwnerMigration
{
    /** The roles that add tasks and are given them (Q128). */
    private const HANDLERS = "ARRAY['case_officer', 'supervisor', 'office_head', 'independent_queue_handler', 'appellate_officer']";

    /** The roles that complete or cancel anyone's task on a case they see (Q128). */
    private const OVERSEERS = "ARRAY['supervisor', 'office_head', 'independent_queue_handler']";

    public function up(): void
    {
        $this->asOwner();
        $handlers = self::HANDLERS;
        $overseers = self::OVERSEERS;

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.tasks (
              id uuid PRIMARY KEY DEFAULT uuidv7(),
              case_id uuid NOT NULL REFERENCES cases.cases (id),
              kind text NOT NULL,
              title text,
              assignee_staff_id uuid NOT NULL REFERENCES access.staff_users (id),
              due_on date NOT NULL,
              starts_at timestamptz,
              place text,
              status text NOT NULL DEFAULT 'open',
              outcome text,
              created_by uuid NOT NULL REFERENCES access.staff_users (id),
              created_role text NOT NULL,
              created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
              closed_by uuid REFERENCES access.staff_users (id),
              closed_role text,
              closed_at timestamptz,
              CONSTRAINT tasks_kind CHECK (kind IN ('task', 'hearing', 'field_visit')),
              CONSTRAINT tasks_status CHECK (status IN ('open', 'done', 'cancelled')),
              CONSTRAINT tasks_title CHECK (title IS NULL OR char_length(title) BETWEEN 3 AND 200),
              CONSTRAINT tasks_place CHECK (place IS NULL OR char_length(place) BETWEEN 3 AND 200),
              CONSTRAINT tasks_outcome CHECK (outcome IS NULL OR char_length(outcome) BETWEEN 3 AND 2000),
              CONSTRAINT tasks_hearing_starts CHECK ((kind = 'hearing') = (starts_at IS NOT NULL)),
              CONSTRAINT tasks_hearing_day CHECK (starts_at IS NULL OR (starts_at AT TIME ZONE 'Africa/Addis_Ababa')::date = due_on),
              CONSTRAINT tasks_closed_whole CHECK ((status = 'open') = (closed_by IS NULL)
                                                   AND (closed_by IS NULL) = (closed_role IS NULL)
                                                   AND (closed_by IS NULL) = (closed_at IS NULL)),
              CONSTRAINT tasks_open_no_outcome CHECK (status <> 'open' OR outcome IS NULL)
            )
            SQL,
            "COMMENT ON TABLE cases.tasks IS 'C05e: tasks, hearings and field visits on a case, each for one person who handles cases; never deleted, texts cleared at the tombstone (Q128).'",
            'CREATE INDEX tasks_case_idx ON cases.tasks (case_id, due_on)',
            "CREATE INDEX tasks_open_assignee_idx ON cases.tasks (assignee_staff_id, due_on) WHERE status = 'open'",

            // Open, then done or cancelled once; only the texts go, at the tombstone.
            <<<'SQL'
            CREATE FUNCTION cases.guard_task() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              tombstoned boolean;
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'tasks are never deleted' USING ERRCODE = '55000';
              END IF;
              SELECT c.tombstoned_at IS NOT NULL INTO tombstoned FROM cases.cases c WHERE c.id = OLD.case_id;
              IF (NEW.id, NEW.case_id, NEW.kind, NEW.assignee_staff_id, NEW.due_on, NEW.starts_at,
                  NEW.created_by, NEW.created_role, NEW.created_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.kind, OLD.assignee_staff_id, OLD.due_on, OLD.starts_at,
                                     OLD.created_by, OLD.created_role, OLD.created_at)
                 OR (OLD.status <> 'open' AND (NEW.status, NEW.closed_by, NEW.closed_role, NEW.closed_at)
                                                IS DISTINCT FROM (OLD.status, OLD.closed_by, OLD.closed_role, OLD.closed_at))
                 OR (NEW.title IS DISTINCT FROM OLD.title AND NOT (tombstoned AND NEW.title IS NULL))
                 OR (NEW.place IS DISTINCT FROM OLD.place AND NOT (tombstoned AND NEW.place IS NULL))
                 OR (NEW.outcome IS DISTINCT FROM OLD.outcome
                     AND NOT (tombstoned AND NEW.outcome IS NULL)
                     AND NOT (OLD.status = 'open' AND NEW.status <> 'open')) THEN
                RAISE EXCEPTION 'a task is done or cancelled once, and otherwise never changes' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_task BEFORE UPDATE OR DELETE ON cases.tasks FOR EACH ROW EXECUTE FUNCTION cases.guard_task()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON cases.tasks FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',

            <<<'SQL'
            CREATE FUNCTION cases.tasks_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.tasks SET title = NULL, place = NULL, outcome = NULL
              WHERE case_id = NEW.id AND (title IS NOT NULL OR place IS NOT NULL OR outcome IS NOT NULL);
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.tasks_tombstoned() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER tasks_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.tasks_tombstoned()
            SQL,

            <<<SQL
            CREATE FUNCTION cases.add_case_task(p_case_id uuid, p_kind text, p_title text, p_assignee uuid,
                                                p_due_on date, p_starts_at timestamptz, p_place text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              staff uuid := access.current_staff_id();
              actor_role text;
              c cases.cases;
              due date;
              assignee_sees boolean;
              made uuid;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) OR c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              actor_role := sla.staff_acts_as({$handlers});
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only the staff who handle cases add tasks' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF c.state NOT IN ('assigned', 'investigation', 'awaiting_citizen', 'on_hold', 'pending_approval', 'appeal') THEN
                RAISE EXCEPTION 'tasks are added while the case is being worked on' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              IF p_kind IS NULL OR p_kind NOT IN ('task', 'hearing', 'field_visit') THEN
                RAISE EXCEPTION 'a task is a task, a hearing or a field visit' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_title IS NULL OR char_length(btrim(p_title, E' \\t\\r\\n')) NOT BETWEEN 3 AND 200 THEN
                RAISE EXCEPTION 'a task has a title of 3 to 200 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_place IS NOT NULL AND char_length(btrim(p_place, E' \\t\\r\\n')) NOT BETWEEN 3 AND 200 THEN
                RAISE EXCEPTION 'a place has 3 to 200 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_kind = 'hearing' THEN
                IF p_starts_at IS NULL OR p_place IS NULL THEN
                  RAISE EXCEPTION 'a hearing has a start time and a place' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                due := sla.local_day(p_starts_at);
                IF p_due_on IS NOT NULL AND p_due_on <> due THEN
                  RAISE EXCEPTION 'a hearing is due on the day it starts' USING ERRCODE = 'invalid_parameter_value';
                END IF;
              ELSE
                IF p_starts_at IS NOT NULL THEN
                  RAISE EXCEPTION 'only a hearing has a start time' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                IF p_kind = 'field_visit' AND p_place IS NULL THEN
                  RAISE EXCEPTION 'a field visit has a place' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                due := p_due_on;
              END IF;
              IF due IS NULL OR due < sla.local_day(now()) THEN
                RAISE EXCEPTION 'a task is due today or later' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF p_assignee IS NULL OR NOT EXISTS (
                   SELECT 1 FROM access.staff_users u JOIN access.role_assignments r ON r.staff_user_id = u.id
                   WHERE u.id = p_assignee AND u.status = 'active'
                     AND r.role = ANY ({$handlers})
                     AND now() <@ tstzrange(r.valid_from, r.valid_to)) THEN
                RAISE EXCEPTION 'a task is for active staff who handle cases' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              -- The same rules as for everyone, for the assignee.
              PERFORM set_config('app.staff_id', p_assignee::text, true);
              assignee_sees := cases.staff_can_see(c);
              PERFORM set_config('app.staff_id', staff::text, true);
              IF NOT assignee_sees THEN
                RAISE EXCEPTION 'the assignee cannot see this case' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              INSERT INTO cases.tasks (case_id, kind, title, assignee_staff_id, due_on, starts_at, place, created_by, created_role)
              VALUES (c.id, p_kind, btrim(p_title, E' \\t\\r\\n'), p_assignee, due, p_starts_at,
                      btrim(p_place, E' \\t\\r\\n'), staff, actor_role)
              RETURNING id INTO made;

              PERFORM audit.append('staff', staff, actor_role, 'task.added', c.id, 'cases.tasks:' || made::text,
                                   jsonb_build_object('kind', p_kind, 'assignee', p_assignee, 'due_on', due), p_source_ip);
              RETURN made;
            END
            \$\$
            SQL,
            "COMMENT ON FUNCTION cases.add_case_task(uuid, text, text, uuid, date, timestamptz, text, inet) IS 'C05e: adds a task, hearing or field visit on a case being worked on, for an active colleague who handles cases and sees it (Q128).'",
            'REVOKE EXECUTE ON FUNCTION cases.add_case_task(uuid, text, text, uuid, date, timestamptz, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.add_case_task(uuid, text, text, uuid, date, timestamptz, text, inet) TO gms_staff',

            // The open task, locked, on a case the person sees; P0002 otherwise.
            <<<'SQL'
            CREATE FUNCTION cases.open_task_for_update(p_task uuid) RETURNS cases.tasks
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              t cases.tasks;
              c cases.cases;
            BEGIN
              SELECT * INTO t FROM cases.tasks WHERE id = p_task FOR UPDATE;
              SELECT * INTO c FROM cases.cases WHERE id = t.case_id;
              IF t.id IS NULL OR access.current_staff_id() IS NULL OR NOT cases.staff_can_see(c) OR c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such task' USING ERRCODE = 'no_data_found';
              END IF;
              IF t.status <> 'open' THEN
                RAISE EXCEPTION 'the task is already done or cancelled' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              RETURN t;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.open_task_for_update(uuid) FROM PUBLIC',

            <<<SQL
            CREATE FUNCTION cases.complete_case_task(p_task uuid, p_outcome text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              t cases.tasks := cases.open_task_for_update(p_task);
              staff uuid := access.current_staff_id();
              actor_role text;
            BEGIN
              IF t.assignee_staff_id = staff THEN
                actor_role := sla.staff_acts_as({$handlers});
              ELSE
                actor_role := sla.staff_acts_as({$overseers});
              END IF;
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'the assignee, a supervisor or an office head completes a task' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_outcome IS NOT NULL AND char_length(btrim(p_outcome, E' \\t\\r\\n')) NOT BETWEEN 3 AND 2000 THEN
                RAISE EXCEPTION 'an outcome has 3 to 2000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_outcome IS NULL AND t.kind <> 'task' THEN
                RAISE EXCEPTION 'a hearing or a field visit says what came of it' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              UPDATE cases.tasks
                 SET status = 'done', outcome = btrim(p_outcome, E' \\t\\r\\n'),
                     closed_by = staff, closed_role = actor_role, closed_at = clock_timestamp()
               WHERE id = t.id;
              PERFORM audit.append('staff', staff, actor_role, 'task.done', t.case_id, 'cases.tasks:' || t.id::text,
                                   jsonb_build_object('kind', t.kind), p_source_ip);
            END
            \$\$
            SQL,
            "COMMENT ON FUNCTION cases.complete_case_task(uuid, text, inet) IS 'C05e: the assignee, a supervisor or an office head marks an open task done; a hearing or field visit says what came of it (Q128).'",
            'REVOKE EXECUTE ON FUNCTION cases.complete_case_task(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.complete_case_task(uuid, text, inet) TO gms_staff',

            <<<SQL
            CREATE FUNCTION cases.cancel_case_task(p_task uuid, p_reason text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              t cases.tasks := cases.open_task_for_update(p_task);
              staff uuid := access.current_staff_id();
              actor_role text;
            BEGIN
              IF t.created_by = staff THEN
                actor_role := sla.staff_acts_as({$handlers});
              ELSE
                actor_role := sla.staff_acts_as({$overseers});
              END IF;
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'whoever added the task, a supervisor or an office head cancels it' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \\t\\r\\n')) NOT BETWEEN 3 AND 2000 THEN
                RAISE EXCEPTION 'a cancelled task gives a reason of 3 to 2000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              UPDATE cases.tasks
                 SET status = 'cancelled', outcome = btrim(p_reason, E' \\t\\r\\n'),
                     closed_by = staff, closed_role = actor_role, closed_at = clock_timestamp()
               WHERE id = t.id;
              PERFORM audit.append('staff', staff, actor_role, 'task.cancelled', t.case_id, 'cases.tasks:' || t.id::text,
                                   jsonb_build_object('kind', t.kind), p_source_ip);
            END
            \$\$
            SQL,
            "COMMENT ON FUNCTION cases.cancel_case_task(uuid, text, inet) IS 'C05e: whoever added an open task, a supervisor or an office head cancels it, with a reason (Q128).'",
            'REVOKE EXECUTE ON FUNCTION cases.cancel_case_task(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.cancel_case_task(uuid, text, inet) TO gms_staff',

            'ALTER TABLE cases.tasks ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.tasks FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.tasks FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = tasks.case_id))',
            'GRANT SELECT ON cases.tasks TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.cancel_case_task(uuid, text, inet)',
            'DROP FUNCTION cases.complete_case_task(uuid, text, inet)',
            'DROP FUNCTION cases.open_task_for_update(uuid)',
            'DROP FUNCTION cases.add_case_task(uuid, text, text, uuid, date, timestamptz, text, inet)',
            'DROP TRIGGER tasks_tombstone ON cases.cases',
            'DROP FUNCTION cases.tasks_tombstoned()',
            'DROP TABLE cases.tasks',
            'DROP FUNCTION cases.guard_task()',
        ]);
    }
};
