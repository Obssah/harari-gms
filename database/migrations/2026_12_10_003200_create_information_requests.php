<?php

use App\Database\OwnerMigration;

/*
| Information requests (issue #137; domain-model.md §1.3 T7, T8, M5;
| data-model.md §3.4; screens A19, C05b). Module M5, Lane 2.
|
| - messaging.information_requests: one per T7. Its question is a staff
|   message in the case thread, so the citizen reads it there and it is
|   cleared at the tombstone with the rest of the thread. At most one is
|   open per case.
| - T7 goes only through messaging.request_information, which needs the
|   question: cases.staff_transition refuses request_information.
| - The citizen answers with citizen.provide_information: the answer is a
|   message in the thread, and T8 resumes the case and its clock. An
|   ordinary message leaves the request open (Q52).
| - Leaving awaiting_citizen any other way ends the open request: staff
|   cancelling it (T8 cancel_request) as "cancelled"; withdrawal, merger
|   or no response (T19, T21, T20) as "case_closed".
| - reminders_sent and last_reminder_at are for the reminder job, which
|   comes with the outbox; T20's no-reply period and reminder are checked
|   there.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE messaging.information_requests (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                message_id uuid NOT NULL UNIQUE REFERENCES messaging.messages (id),
                requested_by uuid NOT NULL REFERENCES access.staff_users (id),
                opened_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                reminders_sent smallint NOT NULL DEFAULT 0 CHECK (reminders_sent BETWEEN 0 AND 10),
                last_reminder_at timestamptz,
                ended_at timestamptz,
                outcome text CHECK (outcome IN ('answered', 'cancelled', 'case_closed')),
                answer_message_id uuid UNIQUE REFERENCES messaging.messages (id),
                CONSTRAINT information_requests_ended CHECK ((ended_at IS NULL) = (outcome IS NULL)),
                CONSTRAINT information_requests_answer CHECK ((outcome = 'answered') = (answer_message_id IS NOT NULL)),
                CONSTRAINT information_requests_ended_after CHECK (ended_at IS NULL OR ended_at >= opened_at),
                CONSTRAINT information_requests_reminded CHECK ((reminders_sent = 0) = (last_reminder_at IS NULL))
            )
            SQL,
            "COMMENT ON TABLE messaging.information_requests IS 'One per T7 (domain-model.md §1.3). The question is message_id, in the case thread; the answer is answer_message_id. Ends once.'",
            'CREATE INDEX information_requests_case_idx ON messaging.information_requests (case_id)',
            'CREATE UNIQUE INDEX information_requests_one_open ON messaging.information_requests (case_id) WHERE ended_at IS NULL',

            // Never deleted. Reminders only go up while it is open; it ends once.
            <<<'SQL'
            CREATE FUNCTION messaging.guard_information_request() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'information requests are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.message_id, NEW.requested_by, NEW.opened_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.message_id, OLD.requested_by, OLD.opened_at)
                 OR OLD.ended_at IS NOT NULL THEN
                RAISE EXCEPTION 'an information request is never changed once made or ended' USING ERRCODE = '55000';
              END IF;
              IF NEW.reminders_sent < OLD.reminders_sent
                 OR (NEW.reminders_sent > OLD.reminders_sent AND NEW.last_reminder_at IS NOT DISTINCT FROM OLD.last_reminder_at)
                 OR (NEW.reminders_sent = OLD.reminders_sent AND NEW.last_reminder_at IS DISTINCT FROM OLD.last_reminder_at) THEN
                RAISE EXCEPTION 'reminders are only counted up, each with its time' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_information_request BEFORE UPDATE OR DELETE ON messaging.information_requests FOR EACH ROW EXECUTE FUNCTION messaging.guard_information_request()',

            // Leaving awaiting_citizen ends the open request. An answer has
            // already ended it; staff going back to investigation cancel it.
            <<<'SQL'
            CREATE FUNCTION messaging.end_information_request() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE messaging.information_requests r
              SET ended_at = clock_timestamp(),
                  outcome = CASE WHEN NEW.state = 'investigation' THEN 'cancelled' ELSE 'case_closed' END
              WHERE r.case_id = NEW.id AND r.ended_at IS NULL;
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER messaging_information_request_ends AFTER UPDATE OF state ON cases.cases FOR EACH ROW
            WHEN (OLD.state = 'awaiting_citizen' AND NEW.state <> 'awaiting_citizen')
            EXECUTE FUNCTION messaging.end_information_request()
            SQL,

            // T7, with its question (screen C05b). A case officer or the
            // independent-queue handler, as the transition rules say.
            <<<'SQL'
            CREATE FUNCTION messaging.request_information(p_case_id uuid, p_question text, p_language text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor uuid := access.current_staff_id();
              actor_role text := sla.staff_acts_as(ARRAY['case_officer', 'independent_queue_handler']);
              question uuid;
              request uuid;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only a case officer or the queue handler asks the citizen for information' USING ERRCODE = '42501';
              END IF;
              IF p_question IS NULL OR btrim(p_question, E' \t\r\n') = '' THEN
                RAISE EXCEPTION 'an information request needs its question' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              PERFORM cases.apply_transition(c.id, 'request_information', 'staff', actor, actor_role, NULL, NULL, NULL, NULL, p_source_ip);
              question := messaging.append(c, 'staff', actor, actor_role, p_question, p_language, p_source_ip);

              INSERT INTO messaging.information_requests (case_id, message_id, requested_by)
              VALUES (c.id, question, actor)
              RETURNING id INTO request;
              RETURN request;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.request_information(uuid, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.request_information(uuid, text, text, inet) TO gms_staff',

            // T7 without a question is refused; everything else is as before.
            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.staff_transition(
                p_case_id uuid,
                p_action text,
                p_role text,
                p_reason_code text DEFAULT NULL,
                p_closure_reason text DEFAULT NULL,
                p_office_id uuid DEFAULT NULL,
                p_primary_case_id uuid DEFAULT NULL,
                p_source_ip inet DEFAULT NULL
            ) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF p_action = 'request_information' THEN
                RAISE EXCEPTION 'an information request needs its question: use messaging.request_information' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              RETURN cases.apply_transition(p_case_id, p_action, 'staff', access.current_staff_id(), p_role,
                p_reason_code, p_closure_reason, p_office_id, p_primary_case_id, p_source_ip);
            END
            $$
            SQL,

            // T8 from the citizen, with the proof (screen A19). The answer
            // is not held to the daily message cap: there is one per request.
            <<<'SQL'
            CREATE FUNCTION citizen.provide_information(p_case_id uuid, p_proof text, p_answer text, p_language text)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              request uuid;
              answer uuid;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              SELECT r.id INTO request FROM messaging.information_requests r WHERE r.case_id = c.id AND r.ended_at IS NULL;
              IF request IS NULL OR c.state <> 'awaiting_citizen' THEN
                RAISE EXCEPTION 'no information request is open on this case' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              answer := messaging.append(c, 'citizen', NULL, NULL, p_answer, p_language, NULL);
              UPDATE messaging.information_requests
              SET ended_at = clock_timestamp(), outcome = 'answered', answer_message_id = answer
              WHERE id = request;

              PERFORM cases.apply_transition(c.id, 'provide_information', 'citizen', NULL, NULL, NULL, NULL, NULL, NULL, NULL);
              RETURN answer;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.provide_information(uuid, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.provide_information(uuid, text, text, text) TO gms_citizen',

            // The open request as the citizen sees it: which message asks.
            <<<'SQL'
            CREATE FUNCTION citizen.open_information_request(p_case_id uuid, p_proof text)
            RETURNS TABLE (question_message_id uuid, asked_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);

              RETURN QUERY
                SELECT r.message_id, r.opened_at
                FROM messaging.information_requests r
                WHERE r.case_id = p_case_id AND r.ended_at IS NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.open_information_request(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.open_information_request(uuid, text) TO gms_citizen',

            'ALTER TABLE messaging.information_requests ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON messaging.information_requests FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON messaging.information_requests TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.open_information_request(uuid, text)',
            'DROP FUNCTION citizen.provide_information(uuid, text, text, text)',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.staff_transition(
                p_case_id uuid,
                p_action text,
                p_role text,
                p_reason_code text DEFAULT NULL,
                p_closure_reason text DEFAULT NULL,
                p_office_id uuid DEFAULT NULL,
                p_primary_case_id uuid DEFAULT NULL,
                p_source_ip inet DEFAULT NULL
            ) RETURNS text
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT cases.apply_transition(p_case_id, p_action, 'staff', access.current_staff_id(), p_role,
                p_reason_code, p_closure_reason, p_office_id, p_primary_case_id, p_source_ip)
            $$
            SQL,
            'DROP FUNCTION messaging.request_information(uuid, text, text, inet)',
            'DROP TRIGGER messaging_information_request_ends ON cases.cases',
            'DROP FUNCTION messaging.end_information_request()',
            'DROP TABLE messaging.information_requests',
            'DROP FUNCTION messaging.guard_information_request()',
        ]);
    }
};
