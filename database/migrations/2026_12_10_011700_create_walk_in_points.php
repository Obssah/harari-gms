<?php

use App\Database\OwnerMigration;

/*
| Walk-in locations for the citizen site's help page (issue #350;
| screen-index.md A29, C14; staff-console-map.md D01; Q135). Module M2,
| Lane 1.
|
| - directory.walk_in_points: where a citizen can file in person with
|   staff help: an office, optionally the kebele where its desk is, the
|   days of the week (1 Monday to 7 Sunday) and the opening and closing
|   times, Addis Ababa wall-clock time. No free text, so nothing here needs
|   a translator: the office, woreda and kebele names are translated as
|   they already are. At most one point per office and kebele; a kebele
|   lies in the office's woreda when the office has one.
| - The content owner adds and changes points, like the rest of the
|   directory (issue #86): staff and the worker read them; a point is
|   never deleted, only made inactive. Each insert and change is audited
|   by directory.audit_change.
| - citizen.walk_in_points(locales): the active points of active offices
|   (and active kebeles), by woreda, office and kebele, with each name in
|   the first language of the chain that has an approved translation.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE directory.walk_in_points (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                office_id uuid NOT NULL REFERENCES directory.offices (id),
                kebele_id uuid REFERENCES directory.kebeles (id),
                days smallint[] NOT NULL,
                opens time NOT NULL,
                closes time NOT NULL,
                active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT walk_in_points_days CHECK (cardinality(days) BETWEEN 1 AND 7
                                                      AND days <@ ARRAY[1, 2, 3, 4, 5, 6, 7]::smallint[]),
                CONSTRAINT walk_in_points_hours CHECK (opens < closes)
            )
            SQL,
            "COMMENT ON TABLE directory.walk_in_points IS 'A29, C14: where a citizen can file in person: an office, its kebele desk, days and Addis Ababa opening times; no free text (Q135).'",
            'CREATE UNIQUE INDEX walk_in_points_one_place ON directory.walk_in_points (office_id, kebele_id) NULLS NOT DISTINCT',

            // A kebele desk lies in the office's woreda, when the office has one.
            <<<'SQL'
            CREATE FUNCTION directory.walk_in_point_place() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NEW.kebele_id IS NOT NULL AND EXISTS (
                SELECT 1 FROM directory.offices o JOIN directory.kebeles k ON k.id = NEW.kebele_id
                WHERE o.id = NEW.office_id AND k.woreda_id <> o.woreda_id
              ) THEN
                RAISE EXCEPTION 'a walk-in desk lies in its office''s woreda' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION directory.walk_in_point_place() FROM PUBLIC',
            'CREATE TRIGGER walk_in_points_place BEFORE INSERT ON directory.walk_in_points FOR EACH ROW EXECUTE FUNCTION directory.walk_in_point_place()',

            'ALTER TABLE directory.walk_in_points ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE directory.walk_in_points FORCE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON directory.walk_in_points FOR SELECT TO gms_staff, gms_worker USING (true)',
            "CREATE POLICY content_owner_inserts ON directory.walk_in_points FOR INSERT TO gms_staff WITH CHECK (directory.staff_acts_as('content_owner'))",
            "CREATE POLICY content_owner_updates ON directory.walk_in_points FOR UPDATE TO gms_staff USING (directory.staff_acts_as('content_owner')) WITH CHECK (directory.staff_acts_as('content_owner'))",
            'GRANT SELECT ON directory.walk_in_points TO gms_staff, gms_worker',
            'GRANT INSERT (office_id, kebele_id, days, opens, closes, active) ON directory.walk_in_points TO gms_staff',
            'GRANT UPDATE (days, opens, closes, active) ON directory.walk_in_points TO gms_staff',
            'CREATE TRIGGER walk_in_points_touch BEFORE UPDATE ON directory.walk_in_points FOR EACH ROW EXECUTE FUNCTION directory.touch()',
            'CREATE TRIGGER walk_in_points_audit AFTER INSERT OR UPDATE ON directory.walk_in_points FOR EACH ROW EXECUTE FUNCTION directory.audit_change()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON directory.walk_in_points FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',

            <<<'SQL'
            CREATE FUNCTION citizen.walk_in_points(p_locales text[] DEFAULT '{}')
            RETURNS TABLE (office_code text, office_name text, office_name_lang text,
                           woreda_code text, woreda_name text, woreda_name_lang text,
                           kebele_code text, kebele_name text, kebele_name_lang text,
                           days smallint[], opens text, closes text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT o.code, onm.text, onm.lang, w.code, wn.text, wn.lang, k.code, kn.text, kn.lang,
                     ARRAY(SELECT DISTINCT d FROM unnest(p.days) AS d ORDER BY d),
                     to_char(p.opens, 'HH24:MI'), to_char(p.closes, 'HH24:MI')
              FROM directory.walk_in_points p
              JOIN directory.offices o ON o.id = p.office_id AND o.active
              LEFT JOIN directory.kebeles k ON k.id = p.kebele_id
              LEFT JOIN directory.woredas w ON w.id = coalesce(o.woreda_id, k.woreda_id)
              CROSS JOIN LATERAL config.translated('directory.offices', o.id, 'name', o.name, p_locales) onm
              CROSS JOIN LATERAL config.translated('directory.woredas', w.id, 'name', w.name, p_locales) wn
              CROSS JOIN LATERAL config.translated('directory.kebeles', k.id, 'name', k.name, p_locales) kn
              WHERE p.active AND (k.id IS NULL OR k.active)
              ORDER BY w.code NULLS FIRST, o.code, k.code NULLS FIRST
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.walk_in_points(text[]) IS 'A29: where to file in person, with translated names, days and Addis Ababa opening times (Q135).'",
            'REVOKE EXECUTE ON FUNCTION citizen.walk_in_points(text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.walk_in_points(text[]) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.walk_in_points(text[])',
            'DROP TABLE directory.walk_in_points',
            'DROP FUNCTION directory.walk_in_point_place()',
        ]);
    }
};
