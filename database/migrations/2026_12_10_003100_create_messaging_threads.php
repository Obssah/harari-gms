<?php

use App\Database\OwnerMigration;

/*
| Case threads and public messages (issue #133; domain-model.md §3.3, M5;
| data-model.md §3.4; screens A18, C05b). Module M5, Lane 2.
|
| - messaging.threads: one public thread per case, made with its first
|   message. It survives closure (FM-054). A merged case keeps its own
|   thread, so each filer sees only their own messages.
| - messaging.messages: append-only. A message is never changed or
|   deleted; the one change allowed is read_at, set once, and the body,
|   cleared when the case is tombstoned (#84).
| - The citizen posts and reads through citizen.post_message and
|   citizen.case_messages, with the proof of the case. Reading marks the
|   staff messages read. Staff are shown by role, never by name.
| - Staff post through messaging.post_message (a case officer, a
|   supervisor or the independent-queue handler who can see the case) and
|   read through RLS; messaging.mark_read marks the citizen's messages read.
| - The citizen posts while the case is open and for the policy's
|   reopen_days after it closed, at most 20 messages a local day (Q51).
| - Audit events carry no text: message.posted, with the author kind.
| - Notices to the citizen (the outbox), information requests and
|   attachments come in their own slices.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE messaging.threads (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL UNIQUE REFERENCES cases.cases (id),
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,
            "COMMENT ON TABLE messaging.threads IS 'One public thread per case (domain-model.md §3.3). Survives closure (FM-054).'",

            <<<'SQL'
            CREATE TABLE messaging.messages (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                thread_id uuid NOT NULL REFERENCES messaging.threads (id),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                author_kind text NOT NULL CHECK (author_kind IN ('citizen', 'staff', 'system')),
                author_staff_id uuid REFERENCES access.staff_users (id),
                author_role text,
                body text CHECK (body IS NULL OR char_length(btrim(body, E' \t\r\n')) BETWEEN 1 AND 4000),
                language text CHECK (language IN ('har', 'om', 'am', 'en', 'und')),
                created_at timestamptz NOT NULL DEFAULT now(),
                read_at timestamptz,
                CONSTRAINT messages_staff_author CHECK ((author_kind = 'staff') = (author_staff_id IS NOT NULL AND author_role IS NOT NULL)),
                CONSTRAINT messages_body_language CHECK ((body IS NULL) = (language IS NULL)),
                CONSTRAINT messages_read_after CHECK (read_at IS NULL OR read_at >= created_at)
            )
            SQL,
            "COMMENT ON TABLE messaging.messages IS 'Append-only (data-model.md §3.4). read_at: when the other side first read it. The body is cleared when the case is tombstoned.'",
            'CREATE INDEX messages_thread_idx ON messaging.messages (thread_id, created_at)',
            'CREATE INDEX messages_case_idx ON messaging.messages (case_id)',

            // Never deleted; read_at is set once; the body only goes, at the tombstone.
            <<<'SQL'
            CREATE FUNCTION messaging.guard_message() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'messages are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.thread_id, NEW.case_id, NEW.author_kind, NEW.author_staff_id, NEW.author_role, NEW.created_at)
                   IS DISTINCT FROM (OLD.id, OLD.thread_id, OLD.case_id, OLD.author_kind, OLD.author_staff_id, OLD.author_role, OLD.created_at)
                 OR (OLD.read_at IS NOT NULL AND NEW.read_at IS DISTINCT FROM OLD.read_at)
                 OR (NEW.body IS NOT NULL AND NEW.body IS DISTINCT FROM OLD.body)
                 OR (NEW.language IS NOT NULL AND NEW.language IS DISTINCT FROM OLD.language) THEN
                RAISE EXCEPTION 'messages are never changed' USING ERRCODE = '55000';
              END IF;
              IF NEW.body IS NULL AND OLD.body IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = NEW.case_id AND c.tombstoned_at IS NOT NULL) THEN
                RAISE EXCEPTION 'a message body goes only at the tombstone' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_message BEFORE UPDATE OR DELETE ON messaging.messages FOR EACH ROW EXECUTE FUNCTION messaging.guard_message()',
            'CREATE TRIGGER threads_never_change BEFORE UPDATE OR DELETE ON messaging.threads FOR EACH ROW EXECUTE FUNCTION sla.refuse_change()',

            <<<'SQL'
            CREATE FUNCTION messaging.case_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE messaging.messages SET body = NULL, language = NULL WHERE case_id = NEW.id AND body IS NOT NULL;
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER messaging_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION messaging.case_tombstoned()
            SQL,

            // ---------------------------------------------------------------
            // Writing a message
            // ---------------------------------------------------------------
            <<<'SQL'
            CREATE FUNCTION messaging.append(
                p_case cases.cases, p_author_kind text, p_staff uuid, p_role text, p_body text, p_language text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              thread uuid;
              msg uuid;
            BEGIN
              IF p_case.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF p_language IS NULL OR p_language NOT IN ('har', 'om', 'am', 'en', 'und') THEN
                RAISE EXCEPTION 'a message needs its language' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              INSERT INTO messaging.threads (case_id) VALUES (p_case.id) ON CONFLICT (case_id) DO NOTHING;
              SELECT t.id INTO thread FROM messaging.threads t WHERE t.case_id = p_case.id;

              INSERT INTO messaging.messages (thread_id, case_id, author_kind, author_staff_id, author_role, body, language, created_at)
              VALUES (thread, p_case.id, p_author_kind, p_staff, p_role, btrim(p_body, E' \t\r\n'), p_language, clock_timestamp())
              RETURNING id INTO msg;

              PERFORM audit.append(p_author_kind, p_staff, p_role, 'message.posted', p_case.id, 'messaging.messages:' || msg::text,
                jsonb_build_object('author_kind', p_author_kind), p_source_ip);
              RETURN msg;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.append(cases.cases, text, uuid, text, text, text, inet) FROM PUBLIC',

            // The citizen, with the proof of the case (screen A18).
            <<<'SQL'
            CREATE FUNCTION citizen.post_message(p_case_id uuid, p_proof text, p_body text, p_language text) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              reopen integer;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              IF c.state = 'closed' THEN
                SELECT v.reopen_days INTO reopen FROM sla.sla_policy_versions v WHERE v.id = c.sla_policy_version_id;
                IF clock_timestamp() > c.closed_at + make_interval(days => coalesce(reopen, 90)) THEN
                  RAISE EXCEPTION 'this case closed too long ago for messages' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;
              END IF;
              IF (SELECT count(*) FROM messaging.messages m
                  WHERE m.case_id = c.id AND m.author_kind = 'citizen'
                    AND sla.local_day(m.created_at) = sla.local_day(clock_timestamp())) >= 20 THEN
                RAISE EXCEPTION 'too many messages today' USING ERRCODE = 'configuration_limit_exceeded';
              END IF;

              RETURN messaging.append(c, 'citizen', NULL, NULL, p_body, p_language, NULL);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.post_message(uuid, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.post_message(uuid, text, text, text) TO gms_citizen',

            // The thread as the citizen sees it: staff by role, never by name.
            // Reading marks the staff messages read.
            <<<'SQL'
            CREATE FUNCTION citizen.case_messages(p_case_id uuid, p_proof text)
            RETURNS TABLE (id uuid, author_kind text, author_role text, body text, language text, created_at timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);

              UPDATE messaging.messages m SET read_at = clock_timestamp()
              WHERE m.case_id = p_case_id AND m.author_kind <> 'citizen' AND m.read_at IS NULL;

              RETURN QUERY
                SELECT m.id, m.author_kind, m.author_role, m.body, m.language, m.created_at
                FROM messaging.messages m WHERE m.case_id = p_case_id
                ORDER BY m.created_at, m.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.case_messages(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_messages(uuid, text) TO gms_citizen',

            // Staff (screen C05b): the composer says "PUBLIC: the citizen will read this".
            <<<'SQL'
            CREATE FUNCTION messaging.post_message(p_case_id uuid, p_body text, p_language text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor_role text := sla.staff_acts_as(ARRAY['case_officer', 'supervisor', 'independent_queue_handler']);
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only a case officer, a supervisor or the queue handler posts to the citizen' USING ERRCODE = '42501';
              END IF;

              RETURN messaging.append(c, 'staff', access.current_staff_id(), actor_role, p_body, p_language, p_source_ip);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.post_message(uuid, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.post_message(uuid, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION messaging.mark_read(p_case_id uuid) RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              n integer;
            BEGIN
              IF sla.staff_acts_as(ARRAY['case_officer', 'supervisor', 'independent_queue_handler']) IS NULL THEN
                RAISE EXCEPTION 'only the case staff mark messages read' USING ERRCODE = '42501';
              END IF;
              UPDATE messaging.messages m SET read_at = clock_timestamp()
              WHERE m.case_id = c.id AND m.author_kind = 'citizen' AND m.read_at IS NULL;
              GET DIAGNOSTICS n = ROW_COUNT;
              RETURN n;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.mark_read(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.mark_read(uuid) TO gms_staff',

            // ---------------------------------------------------------------
            // Who reads what
            // ---------------------------------------------------------------
            'ALTER TABLE messaging.threads ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE messaging.messages ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON messaging.threads FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'CREATE POLICY case_visible ON messaging.messages FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON messaging.threads, messaging.messages TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION messaging.mark_read(uuid)',
            'DROP FUNCTION messaging.post_message(uuid, text, text, inet)',
            'DROP FUNCTION citizen.case_messages(uuid, text)',
            'DROP FUNCTION citizen.post_message(uuid, text, text, text)',
            'DROP FUNCTION messaging.append(cases.cases, text, uuid, text, text, text, inet)',
            'DROP TRIGGER messaging_tombstone ON cases.cases',
            'DROP FUNCTION messaging.case_tombstoned()',
            'DROP TABLE messaging.messages',
            'DROP TABLE messaging.threads',
            'DROP FUNCTION messaging.guard_message()',
        ]);
    }
};
