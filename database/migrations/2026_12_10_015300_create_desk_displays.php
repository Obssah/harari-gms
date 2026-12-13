<?php

use App\Database\OwnerMigration;

/*
| The citizen display paired with a desk, part a: the database (ADR-0030,
| proposed; issue #623; Q174; Q184). Module M1, Lane 1.
|
| - intake.desk_displays: a display enrolled to a walk-in point. An
|   administrator registers it (step-up) with the SHA-256 of a one-time
|   code, valid 10 minutes. The display, on the citizen site, sends the
|   code once with the public half of a P-256 key pair it made itself and
|   the SHA-256 of its own token. Never deleted; retired.
| - intake.display_receipts: a desk filing's receipt, sealed by the staff
|   site to one display's public key (ECDH P-256, HKDF-SHA256, AES-256-GCM).
|   Only the ciphertext, the one-time public key and the nonce are kept,
|   until the display takes them once or 10 minutes pass; the row itself
|   goes after a day. Nothing here can open it.
| - The filing clerk, within 10 minutes and once per case, seals it to an
|   active display of their own office's walk-in points, and for a day may
|   learn 'waiting', 'shown' or 'expired', never more.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE intake.desk_displays (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                walk_in_point_id uuid NOT NULL REFERENCES directory.walk_in_points (id),
                name text NOT NULL CHECK (char_length(btrim(name)) BETWEEN 1 AND 80 AND name = btrim(name)),
                registered_by uuid NOT NULL REFERENCES access.staff_users (id),
                registered_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                code_sha256 bytea UNIQUE CHECK (octet_length(code_sha256) = 32),
                code_expires_at timestamptz NOT NULL,
                public_key bytea CHECK (octet_length(public_key) = 65 AND get_byte(public_key, 0) = 4),
                token_sha256 bytea UNIQUE CHECK (octet_length(token_sha256) = 32),
                enrolled_at timestamptz,
                last_seen_on date,
                retired_by uuid REFERENCES access.staff_users (id),
                retired_at timestamptz,
                CONSTRAINT desk_displays_enrolled CHECK (
                    (enrolled_at IS NULL) = (public_key IS NULL)
                    AND (token_sha256 IS NULL OR enrolled_at IS NOT NULL)
                    AND (enrolled_at IS NULL OR retired_at IS NOT NULL OR token_sha256 IS NOT NULL)
                    AND (enrolled_at IS NULL OR code_sha256 IS NULL)
                    AND (enrolled_at IS NOT NULL OR last_seen_on IS NULL)),
                CONSTRAINT desk_displays_retired CHECK (
                    retired_at IS NULL OR (code_sha256 IS NULL AND token_sha256 IS NULL))
            )
            SQL,
            "COMMENT ON TABLE intake.desk_displays IS 'C14: a citizen display enrolled to a walk-in point; only its public key and the SHA-256 of its token are kept. Never deleted; retired (ADR-0030; Q184).'",
            'CREATE INDEX desk_displays_point_idx ON intake.desk_displays (walk_in_point_id)',
            'ALTER TABLE intake.desk_displays ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE intake.desk_displays FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE FUNCTION intake.guard_desk_display() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'a desk display is never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.walk_in_point_id, NEW.name, NEW.registered_by, NEW.registered_at, NEW.code_expires_at)
                   IS DISTINCT FROM (OLD.id, OLD.walk_in_point_id, OLD.name, OLD.registered_by, OLD.registered_at, OLD.code_expires_at)
                 OR OLD.retired_at IS NOT NULL
                 OR (OLD.public_key IS NOT NULL AND NEW.public_key IS DISTINCT FROM OLD.public_key)
                 OR (OLD.token_sha256 IS NOT NULL AND NEW.token_sha256 IS NOT NULL AND NEW.token_sha256 IS DISTINCT FROM OLD.token_sha256)
                 OR (OLD.enrolled_at IS NOT NULL AND NEW.enrolled_at IS DISTINCT FROM OLD.enrolled_at) THEN
                RAISE EXCEPTION 'a desk display is enrolled once, then only seen or retired' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_desk_display BEFORE UPDATE OR DELETE ON intake.desk_displays FOR EACH ROW EXECUTE FUNCTION intake.guard_desk_display()',

            <<<'SQL'
            CREATE TABLE intake.display_receipts (
                id uuid PRIMARY KEY,
                case_id uuid NOT NULL UNIQUE REFERENCES cases.cases (id),
                display_id uuid NOT NULL REFERENCES intake.desk_displays (id),
                ephemeral_key bytea CHECK (octet_length(ephemeral_key) = 65 AND get_byte(ephemeral_key, 0) = 4),
                nonce bytea CHECK (octet_length(nonce) = 12),
                ciphertext bytea CHECK (octet_length(ciphertext) BETWEEN 17 AND 256),
                sealed_by uuid NOT NULL REFERENCES access.staff_users (id),
                sealed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                expires_at timestamptz NOT NULL,
                taken_at timestamptz,
                wiped_at timestamptz,
                CONSTRAINT display_receipts_expiry CHECK (expires_at = sealed_at + interval '10 minutes'),
                CONSTRAINT display_receipts_sealed CHECK (
                    (wiped_at IS NULL) = (ciphertext IS NOT NULL)
                    AND (ciphertext IS NULL) = (ephemeral_key IS NULL) AND (ciphertext IS NULL) = (nonce IS NULL)
                    AND (taken_at IS NULL OR wiped_at = taken_at))
            )
            SQL,
            "COMMENT ON TABLE intake.display_receipts IS 'C14: a desk filing''s receipt sealed to one display''s public key; ciphertext only, taken once or wiped after 10 minutes, the row deleted after a day (ADR-0030).'",
            'CREATE INDEX display_receipts_display_idx ON intake.display_receipts (display_id) WHERE wiped_at IS NULL',
            'ALTER TABLE intake.display_receipts ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE intake.display_receipts FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE FUNCTION intake.guard_display_receipt() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                IF OLD.wiped_at IS NULL OR OLD.sealed_at > clock_timestamp() - interval '1 day' THEN
                  RAISE EXCEPTION 'a sealed receipt is deleted only a day after it was wiped' USING ERRCODE = '55000';
                END IF;
                RETURN OLD;
              END IF;
              IF (NEW.id, NEW.case_id, NEW.display_id, NEW.sealed_by, NEW.sealed_at, NEW.expires_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.display_id, OLD.sealed_by, OLD.sealed_at, OLD.expires_at)
                 OR OLD.wiped_at IS NOT NULL OR NEW.ciphertext IS NOT NULL THEN
                RAISE EXCEPTION 'a sealed receipt is only taken or wiped, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_display_receipt BEFORE UPDATE OR DELETE ON intake.display_receipts FOR EACH ROW EXECUTE FUNCTION intake.guard_display_receipt()',

            // An administrator registers a display for a walk-in point.
            <<<'SQL'
            CREATE FUNCTION intake.register_desk_display(p_walk_in_point_id uuid, p_name text, p_code_sha256 bytea, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              made uuid;
            BEGIN
              IF staff IS NULL OR NOT directory.staff_acts_as('administrator') THEN
                RAISE EXCEPTION 'only an administrator registers a desk display' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF NOT EXISTS (SELECT 1 FROM directory.walk_in_points WHERE id = p_walk_in_point_id AND active) THEN
                RAISE EXCEPTION 'no such active walk-in point' USING ERRCODE = 'no_data_found';
              END IF;
              IF p_name IS NULL OR char_length(btrim(p_name)) NOT BETWEEN 1 AND 80 THEN
                RAISE EXCEPTION 'the name has 1 to 80 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              PERFORM access.use_step_up('intake.display_register', NULL);

              INSERT INTO intake.desk_displays (walk_in_point_id, name, registered_by, code_sha256, code_expires_at)
              VALUES (p_walk_in_point_id, btrim(p_name), staff, p_code_sha256, clock_timestamp() + interval '10 minutes')
              RETURNING id INTO made;

              PERFORM audit.append('staff', staff, 'administrator', 'desk_display.registered', NULL,
                'intake.desk_displays:' || made::text, jsonb_build_object('walk_in_point_id', p_walk_in_point_id), p_source_ip);
              RETURN made;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION intake.register_desk_display(uuid, text, bytea, inet) IS 'C14: an administrator registers a citizen display for a walk-in point, with the SHA-256 of a one-time enrolment code valid 10 minutes; step-up (ADR-0030; Q184).'",
            'REVOKE EXECUTE ON FUNCTION intake.register_desk_display(uuid, text, bytea, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.register_desk_display(uuid, text, bytea, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION intake.retire_desk_display(p_display_id uuid, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              d intake.desk_displays;
            BEGIN
              IF staff IS NULL OR NOT directory.staff_acts_as('administrator') THEN
                RAISE EXCEPTION 'only an administrator retires a desk display' USING ERRCODE = 'insufficient_privilege';
              END IF;
              SELECT * INTO d FROM intake.desk_displays WHERE id = p_display_id FOR UPDATE;
              IF d.id IS NULL THEN
                RAISE EXCEPTION 'no such desk display' USING ERRCODE = 'no_data_found';
              END IF;
              IF d.retired_at IS NOT NULL THEN
                RAISE EXCEPTION 'this display is already retired' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              PERFORM access.use_step_up('intake.display_retire', NULL);

              UPDATE intake.display_receipts SET ciphertext = NULL, ephemeral_key = NULL, nonce = NULL, wiped_at = clock_timestamp()
              WHERE display_id = d.id AND wiped_at IS NULL;
              UPDATE intake.desk_displays SET code_sha256 = NULL, token_sha256 = NULL, retired_by = staff, retired_at = clock_timestamp()
              WHERE id = d.id;

              PERFORM audit.append('staff', staff, 'administrator', 'desk_display.retired', NULL,
                'intake.desk_displays:' || d.id::text, '{}'::jsonb, p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION intake.retire_desk_display(uuid, inet) IS 'C14: an administrator retires a citizen display; its token stops working and any waiting receipt is wiped; step-up (ADR-0030).'",
            'REVOKE EXECUTE ON FUNCTION intake.retire_desk_display(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.retire_desk_display(uuid, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION intake.list_desk_displays()
            RETURNS TABLE (id uuid, walk_in_point_id uuid, name text, state text, registered_at timestamptz,
                           enrolled_at timestamptz, last_seen_on date, retired_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NOT directory.staff_acts_as('administrator') THEN
                RAISE EXCEPTION 'only an administrator lists the desk displays' USING ERRCODE = 'insufficient_privilege';
              END IF;
              RETURN QUERY
                SELECT d.id, d.walk_in_point_id, d.name,
                       CASE WHEN d.retired_at IS NOT NULL THEN 'retired'
                            WHEN d.enrolled_at IS NOT NULL THEN 'enrolled'
                            WHEN d.code_expires_at > clock_timestamp() THEN 'waiting_for_enrolment'
                            ELSE 'code_expired' END,
                       d.registered_at, d.enrolled_at, d.last_seen_on, d.retired_at
                FROM intake.desk_displays d
                ORDER BY d.retired_at IS NOT NULL, d.registered_at DESC;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION intake.list_desk_displays() IS 'C14: the desk displays and their state, for administrators; never a code, key or token (ADR-0030).'",
            'REVOKE EXECUTE ON FUNCTION intake.list_desk_displays() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.list_desk_displays() TO gms_staff',

            // The display enrols itself on the citizen site, once.
            <<<'SQL'
            CREATE FUNCTION citizen.enrol_desk_display(p_code_sha256 bytea, p_public_key bytea, p_token_sha256 bytea)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              d intake.desk_displays;
            BEGIN
              IF octet_length(p_public_key) IS DISTINCT FROM 65 OR get_byte(p_public_key, 0) <> 4
                 OR octet_length(p_token_sha256) IS DISTINCT FROM 32 THEN
                RAISE EXCEPTION 'not a display key' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              SELECT * INTO d FROM intake.desk_displays
              WHERE code_sha256 = p_code_sha256 AND code_expires_at > clock_timestamp() AND retired_at IS NULL
              FOR UPDATE;
              IF d.id IS NULL THEN
                RAISE EXCEPTION 'no display waits for this code' USING ERRCODE = 'no_data_found';
              END IF;

              UPDATE intake.desk_displays
              SET code_sha256 = NULL, public_key = p_public_key, token_sha256 = p_token_sha256,
                  enrolled_at = clock_timestamp(), last_seen_on = (clock_timestamp() AT TIME ZONE 'Africa/Addis_Ababa')::date
              WHERE id = d.id;

              PERFORM audit.append('system', NULL, NULL, 'desk_display.enrolled', NULL,
                'intake.desk_displays:' || d.id::text, '{}'::jsonb, NULL);
              RETURN d.id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.enrol_desk_display(bytea, bytea, bytea) IS 'C14: a display spends its one-time code and leaves its public key and the SHA-256 of its token (ADR-0030).'",
            'REVOKE EXECUTE ON FUNCTION citizen.enrol_desk_display(bytea, bytea, bytea) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.enrol_desk_display(bytea, bytea, bytea) TO gms_citizen',

            // The display asks whether it is still enrolled, and is seen.
            <<<'SQL'
            CREATE FUNCTION citizen.desk_display(p_token_sha256 bytea) RETURNS TABLE (id uuid, name text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              today date := (clock_timestamp() AT TIME ZONE 'Africa/Addis_Ababa')::date;
            BEGIN
              UPDATE intake.desk_displays d SET last_seen_on = today
              WHERE d.token_sha256 = p_token_sha256 AND d.last_seen_on IS DISTINCT FROM today;
              RETURN QUERY SELECT d.id, d.name FROM intake.desk_displays d WHERE d.token_sha256 = p_token_sha256;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.desk_display(bytea) IS 'C14: the enrolled display that holds this token, if any; marks it seen today (ADR-0030).'",
            'REVOKE EXECUTE ON FUNCTION citizen.desk_display(bytea) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.desk_display(bytea) TO gms_citizen',

            // The display takes the receipt waiting for it, once.
            <<<'SQL'
            CREATE FUNCTION citizen.take_display_receipt(p_token_sha256 bytea)
            RETURNS TABLE (id uuid, display_id uuid, ephemeral_key bytea, nonce bytea, ciphertext bytea, locale text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              d intake.desk_displays;
              r intake.display_receipts;
              now_at timestamptz := clock_timestamp();
            BEGIN
              SELECT * INTO d FROM intake.desk_displays x WHERE x.token_sha256 = p_token_sha256;
              IF d.id IS NULL THEN
                RAISE EXCEPTION 'not an enrolled display' USING ERRCODE = 'insufficient_privilege';
              END IF;
              SELECT * INTO r FROM intake.display_receipts x
              WHERE x.display_id = d.id AND x.wiped_at IS NULL AND x.expires_at > now_at
              ORDER BY x.sealed_at
              LIMIT 1
              FOR UPDATE SKIP LOCKED;
              IF r.id IS NULL THEN
                RETURN;
              END IF;
              UPDATE intake.display_receipts x
              SET ciphertext = NULL, ephemeral_key = NULL, nonce = NULL, taken_at = now_at, wiped_at = now_at
              WHERE x.id = r.id;
              RETURN QUERY SELECT r.id, d.id, r.ephemeral_key, r.nonce, r.ciphertext,
                                  coalesce((SELECT c.locale FROM cases.cases c WHERE c.id = r.case_id), 'en');
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.take_display_receipt(bytea) IS 'C14: hands the display its oldest waiting sealed receipt once and wipes it; never the case (ADR-0030).'",
            'REVOKE EXECUTE ON FUNCTION citizen.take_display_receipt(bytea) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.take_display_receipt(bytea) TO gms_citizen',

            // The filing clerk: which displays, seal, and the state.
            <<<'SQL'
            CREATE FUNCTION intake.desk_displays_for_case(p_case_id uuid) RETURNS TABLE (id uuid, name text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT d.id, d.name
              FROM intake.assisted_intakes a
              JOIN directory.walk_in_points p ON p.office_id = a.office_id AND p.active
              JOIN intake.desk_displays d ON d.walk_in_point_id = p.id
              WHERE a.case_id = p_case_id
                AND a.clerk_id = access.current_staff_id()
                AND a.recorded_at > clock_timestamp() - interval '10 minutes'
                AND d.enrolled_at IS NOT NULL AND d.retired_at IS NULL
              ORDER BY d.name
            $$
            SQL,
            "COMMENT ON FUNCTION intake.desk_displays_for_case(uuid) IS 'C14: the active displays of the filing office''s walk-in points, for the filing clerk within 10 minutes (ADR-0030).'",
            'REVOKE EXECUTE ON FUNCTION intake.desk_displays_for_case(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.desk_displays_for_case(uuid) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION intake.desk_display_key(p_case_id uuid, p_display_id uuid) RETURNS bytea
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT d.public_key FROM intake.desk_displays_for_case(p_case_id) f
              JOIN intake.desk_displays d ON d.id = f.id
              WHERE f.id = p_display_id
            $$
            SQL,
            "COMMENT ON FUNCTION intake.desk_display_key(uuid, uuid) IS 'C14: the public key to seal a receipt to, for the filing clerk and one of the displays offered to them (ADR-0030).'",
            'REVOKE EXECUTE ON FUNCTION intake.desk_display_key(uuid, uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.desk_display_key(uuid, uuid) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION intake.seal_display_receipt(p_id uuid, p_case_id uuid, p_display_id uuid, p_ephemeral_key bytea,
                                                        p_nonce bytea, p_ciphertext bytea, p_source_ip inet)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              a intake.assisted_intakes;
              sealed timestamptz := clock_timestamp();
            BEGIN
              SELECT * INTO a FROM intake.assisted_intakes
              WHERE case_id = p_case_id AND clerk_id = staff AND recorded_at > clock_timestamp() - interval '10 minutes';
              IF a.id IS NULL THEN
                RAISE EXCEPTION 'only the clerk who filed the case shows its receipt, at once' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF NOT EXISTS (SELECT 1 FROM intake.desk_displays_for_case(p_case_id) f WHERE f.id = p_display_id) THEN
                RAISE EXCEPTION 'not an active display of this office' USING ERRCODE = 'insufficient_privilege';
              END IF;

              INSERT INTO intake.display_receipts (id, case_id, display_id, ephemeral_key, nonce, ciphertext, sealed_by, sealed_at, expires_at)
              VALUES (p_id, p_case_id, p_display_id, p_ephemeral_key, p_nonce, p_ciphertext, staff, sealed, sealed + interval '10 minutes');

              PERFORM audit.append('staff', staff, a.clerk_role, 'receipt_display.sealed', p_case_id,
                'intake.desk_displays:' || p_display_id::text, jsonb_build_object('at', 'desk'), p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION intake.seal_display_receipt(uuid, uuid, uuid, bytea, bytea, bytea, inet) IS 'C14: stores a desk filing''s receipt sealed to one display, for the filing clerk within 10 minutes, once per case (ADR-0030; Q174).'",
            'REVOKE EXECUTE ON FUNCTION intake.seal_display_receipt(uuid, uuid, uuid, bytea, bytea, bytea, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.seal_display_receipt(uuid, uuid, uuid, bytea, bytea, bytea, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION intake.display_receipt_state(p_case_id uuid) RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE
                       WHEN r.taken_at IS NOT NULL THEN 'shown'
                       WHEN r.wiped_at IS NOT NULL OR r.expires_at <= clock_timestamp() THEN 'expired'
                       ELSE 'waiting'
                     END
              FROM intake.assisted_intakes a
              JOIN intake.display_receipts r ON r.case_id = a.case_id
              WHERE a.case_id = p_case_id
                AND a.clerk_id = access.current_staff_id()
                AND a.recorded_at > clock_timestamp() - interval '1 day'
            $$
            SQL,
            "COMMENT ON FUNCTION intake.display_receipt_state(uuid) IS 'C14: whether the display took a desk filing''s receipt, for the filing clerk within a day; never its content (ADR-0030).'",
            'REVOKE EXECUTE ON FUNCTION intake.display_receipt_state(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.display_receipt_state(uuid) TO gms_staff',

            // Daily, on the worker: wipe, delete, retire.
            <<<'SQL'
            CREATE FUNCTION intake.tidy_desk_displays() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              n integer := 0;
              k integer;
              d record;
            BEGIN
              UPDATE intake.display_receipts SET ciphertext = NULL, ephemeral_key = NULL, nonce = NULL, wiped_at = clock_timestamp()
              WHERE wiped_at IS NULL AND expires_at <= clock_timestamp();
              GET DIAGNOSTICS k = ROW_COUNT;
              n := n + k;
              DELETE FROM intake.display_receipts WHERE wiped_at IS NOT NULL AND sealed_at <= clock_timestamp() - interval '1 day';
              GET DIAGNOSTICS k = ROW_COUNT;
              n := n + k;

              FOR d IN
                SELECT x.id FROM intake.desk_displays x
                WHERE x.retired_at IS NULL
                  AND ((x.enrolled_at IS NOT NULL AND x.last_seen_on < (clock_timestamp() AT TIME ZONE 'Africa/Addis_Ababa')::date - 30)
                    OR (x.enrolled_at IS NULL AND x.code_expires_at <= clock_timestamp() - interval '1 day'))
                FOR UPDATE
              LOOP
                UPDATE intake.desk_displays SET code_sha256 = NULL, token_sha256 = NULL, retired_at = clock_timestamp() WHERE id = d.id;
                PERFORM audit.append('system', NULL, NULL, 'desk_display.retired', NULL,
                  'intake.desk_displays:' || d.id::text, jsonb_build_object('why', 'unused'), NULL);
                n := n + 1;
              END LOOP;
              RETURN n;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION intake.tidy_desk_displays() IS 'C14, daily: wipes receipts not taken in 10 minutes, deletes them after a day, retires displays unseen for 30 days or never enrolled (ADR-0030).'",
            'REVOKE EXECUTE ON FUNCTION intake.tidy_desk_displays() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.tidy_desk_displays() TO gms_worker',
            'GRANT USAGE ON SCHEMA intake TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'REVOKE USAGE ON SCHEMA intake FROM gms_worker',
            'DROP FUNCTION intake.tidy_desk_displays()',
            'DROP FUNCTION intake.display_receipt_state(uuid)',
            'DROP FUNCTION intake.seal_display_receipt(uuid, uuid, uuid, bytea, bytea, bytea, inet)',
            'DROP FUNCTION intake.desk_display_key(uuid, uuid)',
            'DROP FUNCTION intake.desk_displays_for_case(uuid)',
            'DROP FUNCTION citizen.take_display_receipt(bytea)',
            'DROP FUNCTION citizen.desk_display(bytea)',
            'DROP FUNCTION citizen.enrol_desk_display(bytea, bytea, bytea)',
            'DROP FUNCTION intake.list_desk_displays()',
            'DROP FUNCTION intake.retire_desk_display(uuid, inet)',
            'DROP FUNCTION intake.register_desk_display(uuid, text, bytea, inet)',
            'DROP TABLE intake.display_receipts',
            'DROP FUNCTION intake.guard_display_receipt()',
            'DROP TABLE intake.desk_displays',
            'DROP FUNCTION intake.guard_desk_display()',
        ]);
    }
};
