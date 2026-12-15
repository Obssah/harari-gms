<?php

use App\Database\OwnerMigration;

/*
| CALL by text: a call-back from the desk (ADR-0036 point 4; part c2; issue
| #1020; Q293). Module M1, Lane 1.
|
| - intake.call_backs: one row per CALL. The number is sealed with the new
|   key callback-kek, which the citizen site wraps with and the staff site
|   opens only through intake.show_call_back; the language is kept so the
|   clerk calls in it. Nothing else of the message is kept. The number is
|   wiped when the request is closed, or after 14 days.
| - citizen.request_call_back(locale, sealed number), for gms_citizen,
|   while channel.sms_inbound is on.
| - The queue belongs to the intake clerks of a regional office (one with
|   no woreda), as a text names no office (Q293):
|   intake.list_call_backs() lists the open requests, oldest first;
|   intake.show_call_back(id, ip) returns the sealed number and audits
|   each showing; intake.close_call_back(id, outcome, ip) closes it as
|   filed or not filed and wipes the number.
| - intake.expire_call_backs(), for gms_worker, daily: closes as expired
|   and wipes every request older than 14 days.
| - Each step is audited, with no case: a call-back has none until the
|   clerk files one at the desk page.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $sealed = "'^v1\\.[A-Za-z0-9_-]+\\.[A-Za-z0-9_-]+\\.[A-Za-z0-9_-]+$'";

        $this->run([
            <<<SQL
            CREATE TABLE intake.call_backs (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am', 'en')),
                wrapped_dek text CHECK (wrapped_dek <> ''),
                number_enc text CHECK (number_enc ~ {$sealed}),
                requested_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                shown_by uuid REFERENCES access.staff_users (id),
                shown_at timestamptz,
                closed_by uuid REFERENCES access.staff_users (id),
                closed_at timestamptz,
                outcome text CHECK (outcome IN ('filed', 'not_filed', 'expired')),
                CONSTRAINT call_backs_sealed_while_open CHECK (
                    (closed_at IS NULL) = (number_enc IS NOT NULL) AND (number_enc IS NULL) = (wrapped_dek IS NULL)),
                CONSTRAINT call_backs_outcome CHECK ((closed_at IS NULL) = (outcome IS NULL)),
                CONSTRAINT call_backs_closed_by CHECK (closed_by IS NULL OR outcome IN ('filed', 'not_filed')),
                CONSTRAINT call_backs_shown CHECK ((shown_by IS NULL) = (shown_at IS NULL))
            )
            SQL,
            "COMMENT ON TABLE intake.call_backs IS 'CALL by text (ADR-0036 part c2; Q293): the number sealed with callback-kek and the language, for the desk to call back; wiped when closed or after 14 days.'",
            'CREATE INDEX call_backs_open_idx ON intake.call_backs (requested_at) WHERE closed_at IS NULL',
            'ALTER TABLE intake.call_backs ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE intake.call_backs FORCE ROW LEVEL SECURITY',

            // What was asked never changes; a closed request never opens again.
            <<<'SQL'
            CREATE FUNCTION intake.guard_call_back() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'call-backs are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.locale, NEW.requested_at) IS DISTINCT FROM (OLD.id, OLD.locale, OLD.requested_at)
                 OR OLD.closed_at IS NOT NULL
                 OR (NEW.number_enc IS NOT NULL
                     AND (NEW.wrapped_dek, NEW.number_enc) IS DISTINCT FROM (OLD.wrapped_dek, OLD.number_enc)) THEN
                RAISE EXCEPTION 'a call-back is only shown, then closed, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION intake.guard_call_back() FROM PUBLIC',
            'CREATE TRIGGER guard_call_back BEFORE UPDATE OR DELETE ON intake.call_backs FOR EACH ROW EXECUTE FUNCTION intake.guard_call_back()',

            <<<'SQL'
            CREATE FUNCTION citizen.request_call_back(p_locale text, p_wrapped_dek text, p_number_enc text) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              request uuid;
            BEGIN
              IF NOT config.feature_enabled('channel.sms_inbound') THEN
                RAISE EXCEPTION 'text messages are not taken now' USING ERRCODE = 'feature_not_supported';
              END IF;
              INSERT INTO intake.call_backs (locale, wrapped_dek, number_enc)
              VALUES (p_locale, p_wrapped_dek, p_number_enc)
              RETURNING id INTO request;
              PERFORM audit.append('citizen', NULL, NULL, 'call_back.requested', NULL,
                'intake.call_backs:' || request::text, jsonb_build_object('locale', p_locale), NULL);
              RETURN request;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.request_call_back(text, text, text) IS 'CALL by text: queues a call-back with the number sealed (ADR-0036 part c2; Q293).'",
            'REVOKE EXECUTE ON FUNCTION citizen.request_call_back(text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.request_call_back(text, text, text) TO gms_citizen',

            // The desk of the call-backs: an intake clerk of a regional office.
            <<<'SQL'
            CREATE FUNCTION intake.call_back_clerk() RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1
                FROM access.role_assignments a
                JOIN access.staff_users s ON s.id = a.staff_user_id
                JOIN directory.offices o ON o.id = a.scope_id
                WHERE a.staff_user_id = access.current_staff_id()
                  AND s.status = 'active'
                  AND a.role = 'intake_clerk'
                  AND a.scope_kind = 'office'
                  AND o.woreda_id IS NULL
                  AND now() <@ tstzrange(a.valid_from, a.valid_to))
            $$
            SQL,
            "COMMENT ON FUNCTION intake.call_back_clerk() IS 'Whether the person is an intake clerk of a regional office, who takes the call-backs by text (Q293).'",
            'REVOKE EXECUTE ON FUNCTION intake.call_back_clerk() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.call_back_clerk() TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION intake.list_call_backs()
            RETURNS TABLE (id uuid, locale text, requested_at timestamptz, shown_at timestamptz, shown_by_me boolean)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NOT intake.call_back_clerk() THEN
                RAISE EXCEPTION 'only an intake clerk of a regional office takes call-backs' USING ERRCODE = 'insufficient_privilege';
              END IF;
              RETURN QUERY
                SELECT c.id, c.locale, c.requested_at, c.shown_at, coalesce(c.shown_by = access.current_staff_id(), false)
                FROM intake.call_backs c
                WHERE c.closed_at IS NULL AND c.requested_at > clock_timestamp() - interval '14 days'
                ORDER BY c.requested_at, c.id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION intake.list_call_backs() IS 'C14: the open call-backs by text, oldest first; never the number (Q293).'",
            'REVOKE EXECUTE ON FUNCTION intake.list_call_backs() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.list_call_backs() TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION intake.show_call_back(p_id uuid, p_source_ip inet)
            RETURNS TABLE (wrapped_dek text, number_enc text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              staff uuid := access.current_staff_id();
              c intake.call_backs;
            BEGIN
              IF NOT intake.call_back_clerk() THEN
                RAISE EXCEPTION 'only an intake clerk of a regional office takes call-backs' USING ERRCODE = 'insufficient_privilege';
              END IF;
              SELECT * INTO c FROM intake.call_backs WHERE id = p_id FOR UPDATE;
              IF c.id IS NULL THEN
                RAISE EXCEPTION 'no such call-back' USING ERRCODE = 'no_data_found';
              END IF;
              IF c.closed_at IS NOT NULL OR c.requested_at <= clock_timestamp() - interval '14 days' THEN
                RAISE EXCEPTION 'that call-back is closed' USING ERRCODE = '55000';
              END IF;

              UPDATE intake.call_backs SET shown_by = staff, shown_at = clock_timestamp() WHERE id = p_id;
              PERFORM audit.append('staff', staff, 'intake_clerk', 'call_back.number_shown', NULL,
                'intake.call_backs:' || p_id::text, '{}'::jsonb, p_source_ip);

              wrapped_dek := c.wrapped_dek;
              number_enc := c.number_enc;
              RETURN NEXT;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION intake.show_call_back(uuid, inet) IS 'C14: the sealed number of an open call-back, for the clerk to call; each showing audited (Q293).'",
            'REVOKE EXECUTE ON FUNCTION intake.show_call_back(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.show_call_back(uuid, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION intake.close_call_back(p_id uuid, p_outcome text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              c intake.call_backs;
            BEGIN
              IF NOT intake.call_back_clerk() THEN
                RAISE EXCEPTION 'only an intake clerk of a regional office takes call-backs' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_outcome IS NULL OR p_outcome NOT IN ('filed', 'not_filed') THEN
                RAISE EXCEPTION 'a call-back closes as filed or not filed' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              SELECT * INTO c FROM intake.call_backs WHERE id = p_id FOR UPDATE;
              IF c.id IS NULL THEN
                RAISE EXCEPTION 'no such call-back' USING ERRCODE = 'no_data_found';
              END IF;
              IF c.closed_at IS NOT NULL THEN
                RAISE EXCEPTION 'that call-back is closed' USING ERRCODE = '55000';
              END IF;

              UPDATE intake.call_backs
              SET closed_by = staff, closed_at = clock_timestamp(), outcome = p_outcome, wrapped_dek = NULL, number_enc = NULL
              WHERE id = p_id;
              PERFORM audit.append('staff', staff, 'intake_clerk', 'call_back.closed', NULL,
                'intake.call_backs:' || p_id::text, jsonb_build_object('outcome', p_outcome), p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION intake.close_call_back(uuid, text, inet) IS 'C14: closes a call-back as filed or not filed and wipes the number (Q293).'",
            'REVOKE EXECUTE ON FUNCTION intake.close_call_back(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.close_call_back(uuid, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION intake.expire_call_backs() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r record;
              n integer := 0;
            BEGIN
              FOR r IN
                UPDATE intake.call_backs
                SET closed_at = clock_timestamp(), outcome = 'expired', wrapped_dek = NULL, number_enc = NULL
                WHERE closed_at IS NULL AND requested_at <= clock_timestamp() - interval '14 days'
                RETURNING id
              LOOP
                PERFORM audit.append('system', NULL, NULL, 'call_back.expired', NULL,
                  'intake.call_backs:' || r.id::text, '{}'::jsonb, NULL);
                n := n + 1;
              END LOOP;
              RETURN n;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION intake.expire_call_backs() IS 'Daily: closes the call-backs older than 14 days and wipes their numbers (ADR-0036 point 4; Q293).'",
            'REVOKE EXECUTE ON FUNCTION intake.expire_call_backs() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.expire_call_backs() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION intake.expire_call_backs()',
            'DROP FUNCTION intake.close_call_back(uuid, text, inet)',
            'DROP FUNCTION intake.show_call_back(uuid, inet)',
            'DROP FUNCTION intake.list_call_backs()',
            'DROP FUNCTION intake.call_back_clerk()',
            'DROP FUNCTION citizen.request_call_back(text, text, text)',
            'DROP TABLE intake.call_backs',
            'DROP FUNCTION intake.guard_call_back()',
        ]);
    }
};
