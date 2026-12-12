<?php

use App\Database\OwnerMigration;

/*
| Hotline and emergency numbers on the citizen sites (issue #402; screens
| A01, A02b, B04; Q09, Q160). Module M11, Lane 1.
|
| - config.hotlines: the numbers the citizen sites show, one row per kind
|   from a fixed set (police, ambulance and fire, which are emergency
|   numbers, and the GMS hotline), each with whether the client has
|   confirmed it and whether it is shown. Seeded with the Q09 working
|   numbers, unconfirmed; the GMS hotline has no row until the client
|   gives its number.
| - config.set_hotline: an administrator sets a kind's number, whether it
|   is confirmed and whether it is shown, with a reason and a fresh
|   step-up. Each change is kept and is on the audit chain.
| - citizen.hotlines(): the shown numbers, emergency numbers first, for
|   the citizen API. The numbers are public; nothing about the asker is
|   kept.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $kind = "CHECK (kind IN ('police', 'ambulance', 'fire', 'gms'))";
        $number = "CHECK (number ~ '^[0-9]{3,10}$')";

        $this->run([
            <<<SQL
            CREATE TABLE config.hotlines (
                kind text PRIMARY KEY {$kind},
                number text NOT NULL {$number},
                emergency boolean NOT NULL GENERATED ALWAYS AS (kind <> 'gms') STORED,
                confirmed boolean NOT NULL DEFAULT false,
                shown boolean NOT NULL DEFAULT true,
                changed_by uuid REFERENCES access.staff_users (id),
                changed_at timestamptz,
                CONSTRAINT hotlines_change_named CHECK ((changed_by IS NULL) = (changed_at IS NULL))
            )
            SQL,
            "COMMENT ON TABLE config.hotlines IS 'A01/A02b: the hotline and emergency numbers the citizen sites show; seeded with the Q09 numbers, unconfirmed (Q160).'",
            "INSERT INTO config.hotlines (kind, number) VALUES ('police', '991'), ('ambulance', '907'), ('fire', '939')",

            <<<SQL
            CREATE TABLE config.hotline_changes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                kind text NOT NULL REFERENCES config.hotlines (kind),
                number text NOT NULL {$number},
                confirmed boolean NOT NULL,
                shown boolean NOT NULL,
                reason text NOT NULL CHECK (char_length(btrim(reason)) BETWEEN 10 AND 2000),
                changed_by uuid NOT NULL REFERENCES access.staff_users (id),
                changed_at timestamptz NOT NULL,
                step_up_id uuid NOT NULL REFERENCES access.step_up_grants (id)
            )
            SQL,
            "COMMENT ON TABLE config.hotline_changes IS 'A01/A02b: each change of a hotline number, with who, when and why (Q160).'",
            'CREATE INDEX hotline_changes_kind_idx ON config.hotline_changes (kind, changed_at DESC)',

            'ALTER TABLE config.hotlines ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE config.hotlines FORCE ROW LEVEL SECURITY',
            'ALTER TABLE config.hotline_changes ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE config.hotline_changes FORCE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON config.hotlines FOR SELECT TO gms_staff USING (true)',
            'CREATE POLICY administrators_read ON config.hotline_changes FOR SELECT TO gms_staff USING (access.staff_administers())',
            'GRANT SELECT ON config.hotlines TO gms_staff',
            'GRANT SELECT ON config.hotline_changes TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.set_hotline(p_kind text, p_number text, p_confirmed boolean, p_shown boolean, p_reason text, p_source_ip inet)
            RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              line config.hotlines;
              digits text := regexp_replace(coalesce(p_number, ''), '[\s-]', '', 'g');
              grant_id uuid;
              now_at timestamptz := clock_timestamp();
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator sets a hotline number' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_confirmed IS NULL OR p_shown IS NULL THEN
                RAISE EXCEPTION 'confirmed and shown, or not' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO line FROM config.hotlines h WHERE h.kind = p_kind FOR UPDATE;
              IF FOUND AND line.number = digits AND line.confirmed = p_confirmed AND line.shown = p_shown THEN
                RETURN false;
              END IF;

              grant_id := access.use_step_up('config.hotline', NULL);

              INSERT INTO config.hotlines (kind, number, confirmed, shown, changed_by, changed_at)
              VALUES (p_kind, digits, p_confirmed, p_shown, actor, now_at)
              ON CONFLICT (kind) DO UPDATE
                SET number = EXCLUDED.number, confirmed = EXCLUDED.confirmed, shown = EXCLUDED.shown,
                    changed_by = EXCLUDED.changed_by, changed_at = EXCLUDED.changed_at;
              INSERT INTO config.hotline_changes (kind, number, confirmed, shown, reason, changed_by, changed_at, step_up_id)
              VALUES (p_kind, digits, p_confirmed, p_shown, btrim(p_reason), actor, now_at, grant_id);

              PERFORM audit.append('staff', actor, 'administrator', 'config.hotline_changed', NULL,
                'config.hotlines:' || p_kind,
                jsonb_build_object('kind', p_kind, 'number', digits, 'confirmed', p_confirmed, 'shown', p_shown), p_source_ip);
              RETURN true;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION config.set_hotline(text, text, boolean, boolean, text, inet) IS 'A01/A02b: an administrator sets a hotline number, with a reason and a fresh step-up (Q160).'",
            'REVOKE EXECUTE ON FUNCTION config.set_hotline(text, text, boolean, boolean, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.set_hotline(text, text, boolean, boolean, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION citizen.hotlines()
            RETURNS TABLE (kind text, number text, emergency boolean, confirmed boolean)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT h.kind, h.number, h.emergency, h.confirmed
              FROM config.hotlines h
              WHERE h.shown
              ORDER BY array_position(ARRAY['police', 'ambulance', 'fire', 'gms'], h.kind)
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.hotlines() IS 'A01/A02b: the shown hotline and emergency numbers, emergency first (Q160).'",
            'REVOKE EXECUTE ON FUNCTION citizen.hotlines() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.hotlines() TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.hotlines()',
            'DROP FUNCTION config.set_hotline(text, text, boolean, boolean, text, inet)',
            'DROP TABLE config.hotline_changes',
            'DROP TABLE config.hotlines',
        ]);
    }
};
