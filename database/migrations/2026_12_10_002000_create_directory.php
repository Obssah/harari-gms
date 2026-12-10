<?php

use App\Database\OwnerMigration;

/*
| The directory (issue #86; data-model.md §3.6; staff-console-map.md D01,
| D02 and D09). Module M7, Lane 2.
|
| - Geography: woredas and their kebeles. Org tree: office → unit →
|   position, positions in a line-management tree, and the officials who
|   hold them. Referral destinations for "Is this the right place?".
| - English canonical names on the row; other locales come with
|   config.reference_translations.
| - The content owner adds rows, renames them and deactivates them. Codes
|   and parents never change, and nothing is deleted: cases keep pointing
|   at what they pointed at. Column grants enforce this.
| - Only an administrator links an official to a staff account, and never
|   a link that involves their own account: that link decides whom a case
|   excludes (data-model.md §5.2).
| - Every change writes an audit event.
| - The citizen site reads active woredas, kebeles and referral
|   destinations through citizen.* functions, and nothing else here.
| - A case's kebele must lie in its woreda (a composite foreign key), and a
|   new or changed place must be active.
|
| Not here: foreign keys from offices to cases and staff scopes, and
| recomputing exclusions when the org tree changes (both follow).
*/

return new class extends OwnerMigration
{
    /** @var list<string> */
    private array $tables = ['woredas', 'kebeles', 'offices', 'units', 'positions', 'officials', 'referral_destinations'];

    public function up(): void
    {
        $this->asOwner();

        $code = "CHECK (code ~ '^[A-Z][A-Z0-9-]{1,15}$')";
        $name = 'CHECK (char_length(btrim(name)) BETWEEN 2 AND 160)';
        $stamps = 'active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()';

        $statements = [
            <<<SQL
            CREATE TABLE directory.woredas (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                code text NOT NULL UNIQUE {$code},
                name text NOT NULL {$name},
                kind text NOT NULL CHECK (kind IN ('urban', 'rural')),
                {$stamps}
            )
            SQL,
            "COMMENT ON TABLE directory.woredas IS 'Synthetic until Q06 is answered (A08).'",

            <<<SQL
            CREATE TABLE directory.kebeles (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                woreda_id uuid NOT NULL REFERENCES directory.woredas (id),
                code text NOT NULL {$code},
                name text NOT NULL {$name},
                {$stamps},
                UNIQUE (woreda_id, code),
                UNIQUE (id, woreda_id)
            )
            SQL,
            "COMMENT ON CONSTRAINT kebeles_id_woreda_id_key ON directory.kebeles IS 'Target of the composite foreign key that keeps a case''s kebele inside its woreda.'",

            <<<SQL
            CREATE TABLE directory.offices (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                code text NOT NULL UNIQUE {$code},
                name text NOT NULL {$name},
                woreda_id uuid REFERENCES directory.woredas (id),
                {$stamps}
            )
            SQL,
            "COMMENT ON COLUMN directory.offices.woreda_id IS 'NULL for a regional office.'",

            <<<SQL
            CREATE TABLE directory.units (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                office_id uuid NOT NULL REFERENCES directory.offices (id),
                code text NOT NULL {$code},
                name text NOT NULL {$name},
                {$stamps},
                UNIQUE (office_id, code)
            )
            SQL,

            <<<SQL
            CREATE TABLE directory.positions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                unit_id uuid NOT NULL REFERENCES directory.units (id),
                code text NOT NULL {$code},
                title text NOT NULL CHECK (char_length(btrim(title)) BETWEEN 2 AND 160),
                rank smallint NOT NULL CHECK (rank BETWEEN 1 AND 20),
                parent_position_id uuid REFERENCES directory.positions (id),
                {$stamps},
                UNIQUE (unit_id, code),
                CONSTRAINT positions_not_own_parent CHECK (parent_position_id <> id)
            )
            SQL,
            "COMMENT ON COLUMN directory.positions.rank IS 'Higher is more senior. Q35''s senior-official threshold is a rank.'",
            "COMMENT ON COLUMN directory.positions.parent_position_id IS 'Line manager''s position. A trigger refuses cycles.'",

            <<<'SQL'
            CREATE TABLE directory.officials (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                position_id uuid NOT NULL REFERENCES directory.positions (id),
                display_name text NOT NULL CHECK (char_length(btrim(display_name)) BETWEEN 2 AND 160),
                staff_user_id uuid UNIQUE REFERENCES access.staff_users (id),
                active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,
            "COMMENT ON COLUMN directory.officials.staff_user_id IS 'Set only by directory.link_official (an administrator). An official may have no staff account.'",

            <<<SQL
            CREATE TABLE directory.referral_destinations (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                code text NOT NULL UNIQUE {$code},
                kind text NOT NULL CHECK (kind IN ('anti_corruption', 'ombudsman', 'human_rights', 'police', 'court', 'other')),
                name text NOT NULL {$name},
                contact text NOT NULL CHECK (char_length(btrim(contact)) BETWEEN 2 AND 500),
                hours text CHECK (char_length(btrim(hours)) BETWEEN 2 AND 200),
                {$stamps}
            )
            SQL,

            // Who is acting. SECURITY DEFINER: staff read role assignments
            // but this keeps the rule in one place.
            <<<'SQL'
            CREATE FUNCTION directory.staff_acts_as(p_role text) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1
                FROM access.role_assignments a
                JOIN access.staff_users s ON s.id = a.staff_user_id
                WHERE a.staff_user_id = access.current_staff_id()
                  AND s.status = 'active'
                  AND a.role = p_role
                  AND now() <@ tstzrange(a.valid_from, a.valid_to))
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION directory.staff_acts_as(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION directory.staff_acts_as(text) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION directory.touch() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              NEW.updated_at := now();
              RETURN NEW;
            END
            $$
            SQL,

            // One audit event per insert or real change. A change to the
            // staff link alone is audited by directory.link_official.
            <<<'SQL'
            CREATE FUNCTION directory.audit_change() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              n jsonb := to_jsonb(NEW);
              o jsonb;
              changes jsonb := '{}';
              k text;
            BEGIN
              IF TG_OP = 'UPDATE' THEN
                o := to_jsonb(OLD);
                FOR k IN SELECT jsonb_object_keys(n) LOOP
                  IF k NOT IN ('updated_at', 'staff_user_id') AND o -> k IS DISTINCT FROM n -> k THEN
                    changes := changes || jsonb_build_object(k, jsonb_build_array(o -> k, n -> k));
                  END IF;
                END LOOP;
                IF changes = '{}' THEN
                  RETURN NULL;
                END IF;
              ELSE
                changes := n - 'id' - 'created_at' - 'updated_at' - 'staff_user_id';
              END IF;

              PERFORM audit.append(
                CASE WHEN staff IS NULL THEN 'system' ELSE 'staff' END,
                staff,
                CASE WHEN staff IS NULL THEN NULL ELSE 'content_owner' END,
                CASE TG_OP WHEN 'INSERT' THEN 'directory.created' ELSE 'directory.updated' END,
                NULL,
                'directory.' || TG_TABLE_NAME || ':' || (NEW.id)::text,
                jsonb_build_object('changes', changes),
                NULL);
              RETURN NULL;
            END
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION directory.refuse_position_cycle() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NEW.parent_position_id IS NOT NULL AND EXISTS (
                WITH RECURSIVE up(id, depth) AS (
                  SELECT NEW.parent_position_id, 1
                  UNION ALL
                  SELECT p.parent_position_id, up.depth + 1
                  FROM directory.positions p JOIN up ON p.id = up.id
                  WHERE p.parent_position_id IS NOT NULL AND up.depth < 100
                )
                SELECT 1 FROM up WHERE up.id = NEW.id
              ) THEN
                RAISE EXCEPTION 'a position cannot report to itself through its line managers'
                  USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER positions_no_cycle BEFORE INSERT OR UPDATE OF parent_position_id ON directory.positions FOR EACH ROW EXECUTE FUNCTION directory.refuse_position_cycle()',

            <<<'SQL'
            CREATE FUNCTION directory.link_official(p_official uuid, p_staff uuid, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              o directory.officials;
            BEGIN
              IF actor IS NULL OR NOT directory.staff_acts_as('administrator') THEN
                RAISE EXCEPTION 'only an administrator links an official to a staff account'
                  USING ERRCODE = '42501';
              END IF;

              SELECT * INTO o FROM directory.officials WHERE id = p_official FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such official' USING ERRCODE = 'P0002';
              END IF;

              IF actor = p_staff OR actor = o.staff_user_id THEN
                RAISE EXCEPTION 'an administrator cannot change a link that involves their own account'
                  USING ERRCODE = '42501';
              END IF;

              IF p_staff IS NOT NULL AND NOT EXISTS (
                SELECT 1 FROM access.staff_users s WHERE s.id = p_staff AND s.status = 'active'
              ) THEN
                RAISE EXCEPTION 'no such active staff account' USING ERRCODE = '22023';
              END IF;

              IF o.staff_user_id IS NOT DISTINCT FROM p_staff THEN
                RETURN;
              END IF;

              UPDATE directory.officials SET staff_user_id = p_staff WHERE id = p_official;

              PERFORM audit.append('staff', actor, 'administrator', 'directory.official_linked', NULL,
                'directory.officials:' || p_official::text,
                jsonb_build_object('from', o.staff_user_id, 'to', p_staff), p_source_ip);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION directory.link_official(uuid, uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION directory.link_official(uuid, uuid, inet) TO gms_staff',

            // The citizen site: active places and referrals, nothing else.
            <<<'SQL'
            CREATE FUNCTION citizen.geography()
            RETURNS TABLE (woreda_id uuid, woreda_code text, woreda_name text, woreda_kind text,
                           kebele_id uuid, kebele_code text, kebele_name text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT w.id, w.code, w.name, w.kind, k.id, k.code, k.name
              FROM directory.woredas w
              LEFT JOIN directory.kebeles k ON k.woreda_id = w.id AND k.active
              WHERE w.active
              ORDER BY w.code, k.code
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.geography() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.geography() TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION citizen.referral_destinations()
            RETURNS TABLE (code text, kind text, name text, contact text, hours text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT r.code, r.kind, r.name, r.contact, r.hours
              FROM directory.referral_destinations r
              WHERE r.active
              ORDER BY r.kind, r.code
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.referral_destinations() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.referral_destinations() TO gms_citizen',

            // Cases point at real places, and a kebele lies in its woreda.
            'ALTER TABLE cases.cases ADD CONSTRAINT cases_woreda_fk FOREIGN KEY (woreda_id) REFERENCES directory.woredas (id)',
            'ALTER TABLE cases.cases ADD CONSTRAINT cases_kebele_in_woreda FOREIGN KEY (kebele_id, woreda_id) REFERENCES directory.kebeles (id, woreda_id)',
            'ALTER TABLE cases.cases ADD CONSTRAINT cases_kebele_needs_woreda CHECK (kebele_id IS NULL OR woreda_id IS NOT NULL)',
            'CREATE INDEX cases_woreda_id_idx ON cases.cases (woreda_id)',
            'CREATE INDEX cases_kebele_id_idx ON cases.cases (kebele_id)',

            <<<'SQL'
            CREATE FUNCTION cases.refuse_inactive_place() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NEW.woreda_id IS NOT NULL
                 AND (TG_OP = 'INSERT' OR NEW.woreda_id IS DISTINCT FROM OLD.woreda_id)
                 AND EXISTS (SELECT 1 FROM directory.woredas w WHERE w.id = NEW.woreda_id AND NOT w.active) THEN
                RAISE EXCEPTION 'woreda is not active' USING ERRCODE = '22023';
              END IF;
              IF NEW.kebele_id IS NOT NULL
                 AND (TG_OP = 'INSERT' OR NEW.kebele_id IS DISTINCT FROM OLD.kebele_id)
                 AND EXISTS (SELECT 1 FROM directory.kebeles k WHERE k.id = NEW.kebele_id AND NOT k.active) THEN
                RAISE EXCEPTION 'kebele is not active' USING ERRCODE = '22023';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER cases_active_place BEFORE INSERT OR UPDATE OF woreda_id, kebele_id ON cases.cases FOR EACH ROW EXECUTE FUNCTION cases.refuse_inactive_place()',
        ];

        // Staff and the worker read everything; the content owner inserts and
        // changes only the columns named here.
        $columns = [
            'woredas' => [['code', 'name', 'kind', 'active'], ['name', 'kind', 'active']],
            'kebeles' => [['woreda_id', 'code', 'name', 'active'], ['name', 'active']],
            'offices' => [['code', 'name', 'woreda_id', 'active'], ['name', 'active']],
            'units' => [['office_id', 'code', 'name', 'active'], ['name', 'active']],
            'positions' => [['unit_id', 'code', 'title', 'rank', 'parent_position_id', 'active'], ['title', 'rank', 'parent_position_id', 'active']],
            'officials' => [['position_id', 'display_name', 'active'], ['position_id', 'display_name', 'active']],
            'referral_destinations' => [['code', 'kind', 'name', 'contact', 'hours', 'active'], ['kind', 'name', 'contact', 'hours', 'active']],
        ];

        foreach ($columns as $table => [$insert, $update]) {
            $statements[] = "ALTER TABLE directory.{$table} ENABLE ROW LEVEL SECURITY";
            $statements[] = "CREATE POLICY everyone_reads ON directory.{$table} FOR SELECT TO gms_staff, gms_worker USING (true)";
            $statements[] = "CREATE POLICY content_owner_inserts ON directory.{$table} FOR INSERT TO gms_staff WITH CHECK (directory.staff_acts_as('content_owner'))";
            $statements[] = "CREATE POLICY content_owner_updates ON directory.{$table} FOR UPDATE TO gms_staff USING (directory.staff_acts_as('content_owner')) WITH CHECK (directory.staff_acts_as('content_owner'))";
            $statements[] = "GRANT SELECT ON directory.{$table} TO gms_staff, gms_worker";
            $statements[] = 'GRANT INSERT ('.implode(', ', $insert).") ON directory.{$table} TO gms_staff";
            $statements[] = 'GRANT UPDATE ('.implode(', ', $update).") ON directory.{$table} TO gms_staff";
            $statements[] = "CREATE TRIGGER {$table}_touch BEFORE UPDATE ON directory.{$table} FOR EACH ROW EXECUTE FUNCTION directory.touch()";
            $statements[] = "CREATE TRIGGER {$table}_audit AFTER INSERT OR UPDATE ON directory.{$table} FOR EACH ROW EXECUTE FUNCTION directory.audit_change()";
        }

        $this->run($statements);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP TRIGGER cases_active_place ON cases.cases',
            'DROP FUNCTION cases.refuse_inactive_place()',
            'DROP INDEX cases.cases_kebele_id_idx',
            'DROP INDEX cases.cases_woreda_id_idx',
            'ALTER TABLE cases.cases DROP CONSTRAINT cases_kebele_needs_woreda',
            'ALTER TABLE cases.cases DROP CONSTRAINT cases_kebele_in_woreda',
            'ALTER TABLE cases.cases DROP CONSTRAINT cases_woreda_fk',
            'DROP FUNCTION citizen.referral_destinations()',
            'DROP FUNCTION citizen.geography()',
            'DROP FUNCTION directory.link_official(uuid, uuid, inet)',
            ...array_map(fn (string $t): string => "DROP TABLE directory.{$t}", array_reverse($this->tables)),
            'DROP FUNCTION directory.refuse_position_cycle()',
            'DROP FUNCTION directory.audit_change()',
            'DROP FUNCTION directory.touch()',
            'DROP FUNCTION directory.staff_acts_as(text)',
        ]);
    }
};
