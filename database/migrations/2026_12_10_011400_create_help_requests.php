<?php

use App\Database\OwnerMigration;

/*
| Help from another office, part a (issue #344; feature-matrix FM-042;
| domain-model.md §5 rule 2; sla-escalation.md §3; screen-index.md C05e;
| Q128, Q132). Module M3, Lane 1.
|
| - cases.help_requests: the lead office asks another office one question
|   about a case, due on an Addis Ababa day. The other office answers it or
|   declines it, with a reason; the lead office may withdraw it, with a
|   reason. One open request per case and office. Never deleted; the texts
|   are cleared when the case is tombstoned.
| - cases.ask_office_help(case, office, question, due_on, ip): the staff
|   who add tasks (Q128), on a case they see while it is being worked on.
|   Not for a senior-official case, which stays with the independent queue.
| - cases.answer_help_request / cases.decline_help_request: staff who
|   handle cases in the office asked (a supervisor or office head to
|   decline), and are not excluded from the case.
| - cases.withdraw_help_request: whoever asked, or a supervisor or office
|   head who sees the case.
| - The office asked never sees the case: cases.help_inbox() gives it the
|   question, the office that asked and the due day, and its own reply.
|   The lead office reads the requests of the cases it sees through RLS.
|   Each step is on the audit chain, with no text.
*/

return new class extends OwnerMigration
{
    /** The roles that ask, as for tasks (Q128). */
    private const HANDLERS = "ARRAY['case_officer', 'supervisor', 'office_head', 'independent_queue_handler', 'appellate_officer']";

    /** The roles that withdraw anyone's request on a case they see (Q128). */
    private const OVERSEERS = "ARRAY['supervisor', 'office_head', 'independent_queue_handler']";

    /** The roles in the office asked that answer (Q132). */
    private const HELPERS = "ARRAY['case_officer', 'supervisor', 'office_head']";

    /** The roles in the office asked that decline (Q132). */
    private const DECLINERS = "ARRAY['supervisor', 'office_head']";

    public function up(): void
    {
        $this->asOwner();
        $handlers = self::HANDLERS;
        $overseers = self::OVERSEERS;
        $helpers = self::HELPERS;
        $decliners = self::DECLINERS;

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.help_requests (
              id uuid PRIMARY KEY DEFAULT uuidv7(),
              case_id uuid NOT NULL REFERENCES cases.cases (id),
              from_office_id uuid NOT NULL REFERENCES directory.offices (id),
              to_office_id uuid NOT NULL REFERENCES directory.offices (id),
              question text,
              due_on date NOT NULL,
              status text NOT NULL DEFAULT 'open',
              reply text,
              asked_by uuid NOT NULL REFERENCES access.staff_users (id),
              asked_role text NOT NULL,
              asked_at timestamptz NOT NULL DEFAULT clock_timestamp(),
              closed_by uuid REFERENCES access.staff_users (id),
              closed_role text,
              closed_at timestamptz,
              CONSTRAINT help_requests_other_office CHECK (to_office_id <> from_office_id),
              CONSTRAINT help_requests_status CHECK (status IN ('open', 'answered', 'declined', 'withdrawn')),
              CONSTRAINT help_requests_question CHECK (question IS NULL OR char_length(question) BETWEEN 10 AND 2000),
              CONSTRAINT help_requests_reply CHECK (reply IS NULL OR char_length(reply) BETWEEN 3 AND 2000),
              CONSTRAINT help_requests_closed_whole CHECK ((status = 'open') = (closed_by IS NULL)
                                                           AND (closed_by IS NULL) = (closed_role IS NULL)
                                                           AND (closed_by IS NULL) = (closed_at IS NULL)),
              CONSTRAINT help_requests_open_no_reply CHECK (status <> 'open' OR reply IS NULL)
            )
            SQL,
            "COMMENT ON TABLE cases.help_requests IS 'FM-042: a question from the lead office to another office about a case; never deleted, texts cleared at the tombstone (Q132).'",
            'CREATE INDEX help_requests_case_idx ON cases.help_requests (case_id, asked_at)',
            "CREATE UNIQUE INDEX help_requests_one_open ON cases.help_requests (case_id, to_office_id) WHERE status = 'open'",
            "CREATE INDEX help_requests_open_office_idx ON cases.help_requests (to_office_id, due_on) WHERE status = 'open'",

            // Open, then answered, declined or withdrawn once; only the texts go, at the tombstone.
            <<<'SQL'
            CREATE FUNCTION cases.guard_help_request() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              tombstoned boolean;
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'help requests are never deleted' USING ERRCODE = '55000';
              END IF;
              SELECT c.tombstoned_at IS NOT NULL INTO tombstoned FROM cases.cases c WHERE c.id = OLD.case_id;
              IF (NEW.id, NEW.case_id, NEW.from_office_id, NEW.to_office_id, NEW.due_on,
                  NEW.asked_by, NEW.asked_role, NEW.asked_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.from_office_id, OLD.to_office_id, OLD.due_on,
                                     OLD.asked_by, OLD.asked_role, OLD.asked_at)
                 OR (OLD.status <> 'open' AND (NEW.status, NEW.closed_by, NEW.closed_role, NEW.closed_at)
                                                IS DISTINCT FROM (OLD.status, OLD.closed_by, OLD.closed_role, OLD.closed_at))
                 OR (NEW.question IS DISTINCT FROM OLD.question AND NOT (tombstoned AND NEW.question IS NULL))
                 OR (NEW.reply IS DISTINCT FROM OLD.reply
                     AND NOT (tombstoned AND NEW.reply IS NULL)
                     AND NOT (OLD.status = 'open' AND NEW.status <> 'open')) THEN
                RAISE EXCEPTION 'a help request is closed once, and otherwise never changes' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.guard_help_request() FROM PUBLIC',
            'CREATE TRIGGER guard_help_request BEFORE UPDATE OR DELETE ON cases.help_requests FOR EACH ROW EXECUTE FUNCTION cases.guard_help_request()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON cases.help_requests FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',

            <<<'SQL'
            CREATE FUNCTION cases.help_requests_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.help_requests SET question = NULL, reply = NULL
              WHERE case_id = NEW.id AND (question IS NOT NULL OR reply IS NOT NULL);
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.help_requests_tombstoned() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER help_requests_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.help_requests_tombstoned()
            SQL,

            // The role in which the current staff member helps with a request: one of $helpers
            // (or $decliners), scoped to the office asked, not excluded from the case; NULL otherwise.
            <<<'SQL'
            CREATE FUNCTION cases.helps_with(p_request cases.help_requests, p_roles text[]) RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT sla.staff_acts_as(p_roles)
              WHERE EXISTS (SELECT 1 FROM access.staff_scopes s
                            WHERE s.staff_user_id = access.current_staff_id() AND s.office_id = p_request.to_office_id)
                AND NOT EXISTS (SELECT 1 FROM cases.case_exclusions e
                                WHERE e.case_id = p_request.case_id AND e.staff_id = access.current_staff_id())
                AND EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = p_request.case_id AND c.tombstoned_at IS NULL)
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.helps_with(cases.help_requests, text[]) FROM PUBLIC',

            <<<SQL
            CREATE FUNCTION cases.ask_office_help(p_case_id uuid, p_office uuid, p_question text, p_due_on date, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              staff uuid := access.current_staff_id();
              actor_role text;
              c cases.cases;
              question text := btrim(p_question, E' \\t\\r\\n');
              made uuid;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) OR c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              actor_role := sla.staff_acts_as({$handlers});
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only the staff who handle cases ask another office for help' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF c.state NOT IN ('assigned', 'investigation', 'awaiting_citizen', 'on_hold', 'pending_approval', 'appeal') THEN
                RAISE EXCEPTION 'help is asked while the case is being worked on' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF c.sensitivity = 'senior_official' THEN
                RAISE EXCEPTION 'a senior-official case stays with the independent queue' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF p_office IS NULL OR p_office = c.lead_office_id
                 OR NOT EXISTS (SELECT 1 FROM directory.offices o WHERE o.id = p_office AND o.active) THEN
                RAISE EXCEPTION 'help is asked of another active office' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF question IS NULL OR char_length(question) NOT BETWEEN 10 AND 2000 THEN
                RAISE EXCEPTION 'a question has 10 to 2000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_due_on IS NULL OR p_due_on < sla.local_day(now()) THEN
                RAISE EXCEPTION 'an answer is due today or later' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF EXISTS (SELECT 1 FROM cases.help_requests h
                         WHERE h.case_id = c.id AND h.to_office_id = p_office AND h.status = 'open') THEN
                RAISE EXCEPTION 'that office already has an open request on this case' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              INSERT INTO cases.help_requests (case_id, from_office_id, to_office_id, question, due_on, asked_by, asked_role)
              VALUES (c.id, c.lead_office_id, p_office, question, p_due_on, staff, actor_role)
              RETURNING id INTO made;

              PERFORM audit.append('staff', staff, actor_role, 'help.asked', c.id, 'cases.help_requests:' || made::text,
                                   jsonb_build_object('office', p_office, 'due_on', p_due_on), p_source_ip);
              RETURN made;
            END
            \$\$
            SQL,
            "COMMENT ON FUNCTION cases.ask_office_help(uuid, uuid, text, date, inet) IS 'FM-042: the lead office asks another office one question about a case being worked on (Q132).'",
            'REVOKE EXECUTE ON FUNCTION cases.ask_office_help(uuid, uuid, text, date, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.ask_office_help(uuid, uuid, text, date, inet) TO gms_staff',

            // The open request, locked; P0002 for anyone who may not act on it from this side.
            <<<'SQL'
            CREATE FUNCTION cases.open_help_request_for_update(p_request uuid, p_side text) RETURNS cases.help_requests
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r cases.help_requests;
              c cases.cases;
              reaches boolean;
            BEGIN
              SELECT * INTO r FROM cases.help_requests WHERE id = p_request FOR UPDATE;
              SELECT * INTO c FROM cases.cases WHERE id = r.case_id;
              reaches := r.id IS NOT NULL AND access.current_staff_id() IS NOT NULL AND c.tombstoned_at IS NULL
                AND CASE p_side
                      WHEN 'asked' THEN cases.helps_with(r, ARRAY['case_officer', 'supervisor', 'office_head']) IS NOT NULL
                      ELSE cases.staff_can_see(c)
                    END;
              IF NOT coalesce(reaches, false) THEN
                RAISE EXCEPTION 'no such help request' USING ERRCODE = 'no_data_found';
              END IF;
              IF r.status <> 'open' THEN
                RAISE EXCEPTION 'the request is already answered, declined or withdrawn' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              RETURN r;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.open_help_request_for_update(uuid, text) FROM PUBLIC',

            <<<SQL
            CREATE FUNCTION cases.answer_help_request(p_request uuid, p_answer text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              r cases.help_requests := cases.open_help_request_for_update(p_request, 'asked');
              staff uuid := access.current_staff_id();
              actor_role text := cases.helps_with(r, {$helpers});
              answer text := btrim(p_answer, E' \\t\\r\\n');
            BEGIN
              IF answer IS NULL OR char_length(answer) NOT BETWEEN 3 AND 2000 THEN
                RAISE EXCEPTION 'an answer has 3 to 2000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              UPDATE cases.help_requests
                 SET status = 'answered', reply = answer,
                     closed_by = staff, closed_role = actor_role, closed_at = clock_timestamp()
               WHERE id = r.id;
              PERFORM audit.append('staff', staff, actor_role, 'help.answered', r.case_id, 'cases.help_requests:' || r.id::text,
                                   jsonb_build_object('office', r.to_office_id), p_source_ip);
            END
            \$\$
            SQL,
            "COMMENT ON FUNCTION cases.answer_help_request(uuid, text, inet) IS 'FM-042: staff who handle cases in the office asked answer an open request (Q132).'",
            'REVOKE EXECUTE ON FUNCTION cases.answer_help_request(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.answer_help_request(uuid, text, inet) TO gms_staff',

            <<<SQL
            CREATE FUNCTION cases.decline_help_request(p_request uuid, p_reason text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              r cases.help_requests := cases.open_help_request_for_update(p_request, 'asked');
              staff uuid := access.current_staff_id();
              actor_role text := cases.helps_with(r, {$decliners});
              reason text := btrim(p_reason, E' \\t\\r\\n');
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'a supervisor or office head of the office asked declines a request' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF reason IS NULL OR char_length(reason) NOT BETWEEN 3 AND 2000 THEN
                RAISE EXCEPTION 'a declined request gives a reason of 3 to 2000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              UPDATE cases.help_requests
                 SET status = 'declined', reply = reason,
                     closed_by = staff, closed_role = actor_role, closed_at = clock_timestamp()
               WHERE id = r.id;
              PERFORM audit.append('staff', staff, actor_role, 'help.declined', r.case_id, 'cases.help_requests:' || r.id::text,
                                   jsonb_build_object('office', r.to_office_id), p_source_ip);
            END
            \$\$
            SQL,
            "COMMENT ON FUNCTION cases.decline_help_request(uuid, text, inet) IS 'FM-042: a supervisor or office head of the office asked declines an open request, with a reason (Q132).'",
            'REVOKE EXECUTE ON FUNCTION cases.decline_help_request(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.decline_help_request(uuid, text, inet) TO gms_staff',

            <<<SQL
            CREATE FUNCTION cases.withdraw_help_request(p_request uuid, p_reason text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              r cases.help_requests := cases.open_help_request_for_update(p_request, 'asking');
              staff uuid := access.current_staff_id();
              actor_role text;
              reason text := btrim(p_reason, E' \\t\\r\\n');
            BEGIN
              IF r.asked_by = staff THEN
                actor_role := sla.staff_acts_as({$handlers});
              ELSE
                actor_role := sla.staff_acts_as({$overseers});
              END IF;
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'whoever asked, a supervisor or an office head withdraws a request' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF reason IS NULL OR char_length(reason) NOT BETWEEN 3 AND 2000 THEN
                RAISE EXCEPTION 'a withdrawn request gives a reason of 3 to 2000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              UPDATE cases.help_requests
                 SET status = 'withdrawn', reply = reason,
                     closed_by = staff, closed_role = actor_role, closed_at = clock_timestamp()
               WHERE id = r.id;
              PERFORM audit.append('staff', staff, actor_role, 'help.withdrawn', r.case_id, 'cases.help_requests:' || r.id::text,
                                   jsonb_build_object('office', r.to_office_id), p_source_ip);
            END
            \$\$
            SQL,
            "COMMENT ON FUNCTION cases.withdraw_help_request(uuid, text, inet) IS 'FM-042: whoever asked, a supervisor or an office head who sees the case withdraws an open request, with a reason (Q132).'",
            'REVOKE EXECUTE ON FUNCTION cases.withdraw_help_request(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.withdraw_help_request(uuid, text, inet) TO gms_staff',

            // The office asked sees the question, never the case.
            <<<SQL
            CREATE FUNCTION cases.help_inbox()
            RETURNS TABLE (id uuid, from_office_id uuid, from_office_name text, to_office_id uuid, to_office_name text,
                           question text, due_on date, asked_at timestamptz, status text, reply text, closed_at timestamptz)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
              SELECT h.id, h.from_office_id, f.name, h.to_office_id, t.name,
                     h.question, h.due_on, h.asked_at, h.status, h.reply, h.closed_at
              FROM cases.help_requests h
              JOIN directory.offices f ON f.id = h.from_office_id
              JOIN directory.offices t ON t.id = h.to_office_id
              WHERE cases.helps_with(h, {$helpers}) IS NOT NULL
              ORDER BY h.status <> 'open', CASE WHEN h.status = 'open' THEN h.due_on END,
                       h.closed_at DESC, h.asked_at, h.id
            \$\$
            SQL,
            "COMMENT ON FUNCTION cases.help_inbox() IS 'FM-042: the requests to the offices the person handles cases in, open first by due day: the question, the office that asked and the reply, never the case (Q132).'",
            'REVOKE EXECUTE ON FUNCTION cases.help_inbox() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.help_inbox() TO gms_staff',

            'ALTER TABLE cases.help_requests ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.help_requests FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.help_requests FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = help_requests.case_id))',
            'GRANT SELECT ON cases.help_requests TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.help_inbox()',
            'DROP FUNCTION cases.withdraw_help_request(uuid, text, inet)',
            'DROP FUNCTION cases.decline_help_request(uuid, text, inet)',
            'DROP FUNCTION cases.answer_help_request(uuid, text, inet)',
            'DROP FUNCTION cases.open_help_request_for_update(uuid, text)',
            'DROP FUNCTION cases.ask_office_help(uuid, uuid, text, date, inet)',
            'DROP FUNCTION cases.helps_with(cases.help_requests, text[])',
            'DROP TRIGGER help_requests_tombstone ON cases.cases',
            'DROP FUNCTION cases.help_requests_tombstoned()',
            'DROP TABLE cases.help_requests',
            'DROP FUNCTION cases.guard_help_request()',
        ]);
    }
};
