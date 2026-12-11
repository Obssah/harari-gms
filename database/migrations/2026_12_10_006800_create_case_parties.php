<?php

use App\Database\OwnerMigration;

/*
| Reported parties and the exclusions they drive (issue #226;
| domain-model.md §5; data-model.md §3.1 cases.case_parties and §5.2;
| Q35; Q81). Module M3, Lane 1.
|
| - cases.case_parties: an office a case is about, with the official it
|   names, or "unknown official" (official_id NULL). One open party per
|   case and official, and one open unknown-official party per case and
|   office. Never deleted; removed once, with a reason.
| - cases.refresh_exclusions(case): derives the case's reported_official
|   and line_manager exclusions from its open parties and the directory.
|   The named official's staff account is excluded, and so is the staff
|   account of every official in the position directly above theirs (Q35:
|   the direct supervisor). An unknown official excludes nobody. Rows of
|   the sources declaration and manual are never touched; rows still
|   derived keep their created_at.
| - cases.add_party(case, office, official, ip): triage, the officer or
|   their seniors, who can see the case. The official is in that office.
|   Any state, never a tombstoned case. Whoever is excluded loses sight
|   of the case at once, the person adding included.
| - cases.remove_party(party, reason, ip): a supervisor or above, who can
|   see the case, with a reason and a step-up for case.party_remove:
|   removing a party can show the case to an official again.
| - Audited on the case as case.party_added and case.party_removed,
|   without names or the reason.
| - Recomputed when the directory changes (domain-model.md §5 rule 3): an
|   official added, linked to a staff account or moved, or a position
|   given another line manager. Every case with an open named party is
|   refreshed.
| - Staff read the parties of the cases they can see, through RLS.
*/

return new class extends OwnerMigration
{
    /** The roles that add a party (Q81, as SetUrgent in Q64). */
    private const ADDERS = "ARRAY['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head']";

    /** The roles that remove one (Q81). */
    private const REMOVERS = "ARRAY['supervisor', 'office_head', 'grievance_office_head']";

    public function up(): void
    {
        $this->asOwner();
        $adders = self::ADDERS;
        $removers = self::REMOVERS;

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.case_parties (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                office_id uuid NOT NULL REFERENCES directory.offices (id),
                official_id uuid REFERENCES directory.officials (id),
                is_unknown_official boolean NOT NULL GENERATED ALWAYS AS (official_id IS NULL) STORED,
                added_by uuid NOT NULL REFERENCES access.staff_users (id),
                added_role text NOT NULL,
                added_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                removed_by uuid REFERENCES access.staff_users (id),
                removed_at timestamptz,
                remove_reason text CHECK (char_length(btrim(remove_reason, E' \t\r\n')) BETWEEN 1 AND 1000),
                CONSTRAINT case_parties_removed CHECK (
                  (removed_by IS NULL) = (removed_at IS NULL) AND (removed_at IS NULL) = (remove_reason IS NULL)),
                CONSTRAINT case_parties_removed_after CHECK (removed_at IS NULL OR removed_at >= added_at)
            )
            SQL,
            "COMMENT ON TABLE cases.case_parties IS 'The offices and officials a case is about (domain-model.md §5; Q81). Drives cases.case_exclusions. Never deleted; removed once.'",
            'CREATE UNIQUE INDEX case_parties_one_open_official ON cases.case_parties (case_id, official_id) WHERE removed_at IS NULL AND official_id IS NOT NULL',
            'CREATE UNIQUE INDEX case_parties_one_open_unknown ON cases.case_parties (case_id, office_id) WHERE removed_at IS NULL AND official_id IS NULL',
            'CREATE INDEX case_parties_official_idx ON cases.case_parties (official_id)',

            // Never deleted; removed once, and nothing else changes.
            <<<'SQL'
            CREATE FUNCTION cases.guard_case_party() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'case parties are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.office_id, NEW.official_id, NEW.added_by, NEW.added_role, NEW.added_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.office_id, OLD.official_id, OLD.added_by, OLD.added_role, OLD.added_at)
                 OR OLD.removed_at IS NOT NULL THEN
                RAISE EXCEPTION 'a case party is only removed, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_case_party BEFORE UPDATE OR DELETE ON cases.case_parties FOR EACH ROW EXECUTE FUNCTION cases.guard_case_party()',

            // For the owner's functions only: no grant.
            <<<'SQL'
            CREATE FUNCTION cases.refresh_exclusions(p_case_id uuid) RETURNS void
            LANGUAGE sql
            SET search_path = pg_catalog, pg_temp
            AS $$
              WITH derived AS (
                SELECT DISTINCT o.staff_user_id AS staff_id, 'reported_official' AS source
                FROM cases.case_parties p
                JOIN directory.officials o ON o.id = p.official_id
                WHERE p.case_id = p_case_id AND p.removed_at IS NULL AND o.staff_user_id IS NOT NULL
                UNION
                SELECT DISTINCT m.staff_user_id, 'line_manager'
                FROM cases.case_parties p
                JOIN directory.officials o ON o.id = p.official_id
                JOIN directory.positions pos ON pos.id = o.position_id
                JOIN directory.officials m ON m.position_id = pos.parent_position_id
                WHERE p.case_id = p_case_id AND p.removed_at IS NULL AND m.staff_user_id IS NOT NULL
              ),
              gone AS (
                DELETE FROM cases.case_exclusions e
                WHERE e.case_id = p_case_id AND e.source IN ('reported_official', 'line_manager')
                  AND NOT EXISTS (SELECT 1 FROM derived d WHERE d.staff_id = e.staff_id AND d.source = e.source)
              )
              INSERT INTO cases.case_exclusions (case_id, staff_id, source)
              SELECT p_case_id, d.staff_id, d.source FROM derived d
              ON CONFLICT (case_id, staff_id, source) DO NOTHING
            $$
            SQL,
            "COMMENT ON FUNCTION cases.refresh_exclusions(uuid) IS 'Derives the reported_official and line_manager exclusions of a case (domain-model.md §5; Q35; Q81). Leaves declaration and manual rows alone.'",
            'REVOKE EXECUTE ON FUNCTION cases.refresh_exclusions(uuid) FROM PUBLIC',

            <<<SQL
            CREATE FUNCTION cases.add_party(p_case_id uuid, p_office_id uuid, p_official_id uuid, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              c cases.cases;
              staff uuid := access.current_staff_id();
              actor_role text;
              official_office uuid;
              party uuid;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) OR c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              actor_role := sla.staff_acts_as({$adders});
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only triage, the officer or their seniors name a party' USING ERRCODE = '42501';
              END IF;
              IF p_office_id IS NULL OR NOT EXISTS (SELECT 1 FROM directory.offices WHERE id = p_office_id) THEN
                RAISE EXCEPTION 'no such office' USING ERRCODE = '22023';
              END IF;
              IF p_official_id IS NOT NULL THEN
                SELECT u.office_id INTO official_office
                FROM directory.officials o
                JOIN directory.positions pos ON pos.id = o.position_id
                JOIN directory.units u ON u.id = pos.unit_id
                WHERE o.id = p_official_id;
                IF official_office IS DISTINCT FROM p_office_id THEN
                  RAISE EXCEPTION 'the official is not in that office' USING ERRCODE = '22023';
                END IF;
              END IF;
              IF EXISTS (SELECT 1 FROM cases.case_parties p
                         WHERE p.case_id = c.id AND p.removed_at IS NULL
                           AND (p.official_id = p_official_id OR (p_official_id IS NULL AND p.official_id IS NULL AND p.office_id = p_office_id))) THEN
                RAISE EXCEPTION 'the case already names this party' USING ERRCODE = '55000';
              END IF;

              INSERT INTO cases.case_parties (case_id, office_id, official_id, added_by, added_role)
              VALUES (c.id, p_office_id, p_official_id, staff, actor_role)
              RETURNING id INTO party;
              PERFORM cases.refresh_exclusions(c.id);

              PERFORM audit.append('staff', staff, actor_role, 'case.party_added', c.id,
                'cases.case_parties:' || party::text, '{}'::jsonb, p_source_ip);
              RETURN party;
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.add_party(uuid, uuid, uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.add_party(uuid, uuid, uuid, inet) TO gms_staff',

            <<<SQL
            CREATE FUNCTION cases.remove_party(p_party_id uuid, p_reason text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              p cases.case_parties;
              c cases.cases;
              staff uuid := access.current_staff_id();
              actor_role text;
            BEGIN
              SELECT * INTO p FROM cases.case_parties WHERE id = p_party_id;
              SELECT * INTO c FROM cases.cases WHERE id = p.case_id FOR UPDATE;
              IF p.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) OR c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such party' USING ERRCODE = 'P0002';
              END IF;
              actor_role := sla.staff_acts_as({$removers});
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'removing a party needs a supervisor' USING ERRCODE = '42501';
              END IF;
              SELECT * INTO p FROM cases.case_parties WHERE id = p.id FOR UPDATE;
              IF p.removed_at IS NOT NULL THEN
                RAISE EXCEPTION 'this party is already removed' USING ERRCODE = '55000';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \\t\\r\\n')) NOT BETWEEN 1 AND 1000 THEN
                RAISE EXCEPTION 'the reason has 1 to 1000 characters' USING ERRCODE = '22023';
              END IF;
              PERFORM access.use_step_up('case.party_remove', c.id);

              UPDATE cases.case_parties
                 SET removed_by = staff, removed_at = clock_timestamp(), remove_reason = btrim(p_reason, E' \\t\\r\\n')
               WHERE id = p.id;
              PERFORM cases.refresh_exclusions(c.id);

              PERFORM audit.append('staff', staff, actor_role, 'case.party_removed', c.id,
                'cases.case_parties:' || p.id::text, '{}'::jsonb, p_source_ip);
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.remove_party(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.remove_party(uuid, text, inet) TO gms_staff',

            // The directory changed: refresh every case that names an official.
            <<<'SQL'
            CREATE FUNCTION cases.refresh_exclusions_after_directory_change() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM cases.refresh_exclusions(x.case_id)
              FROM (SELECT DISTINCT p.case_id FROM cases.case_parties p
                    WHERE p.removed_at IS NULL AND p.official_id IS NOT NULL) x;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.refresh_exclusions_after_directory_change() FROM PUBLIC',
            'CREATE TRIGGER officials_refresh_exclusions AFTER INSERT OR UPDATE OF staff_user_id, position_id ON directory.officials FOR EACH STATEMENT EXECUTE FUNCTION cases.refresh_exclusions_after_directory_change()',
            'CREATE TRIGGER positions_refresh_exclusions AFTER UPDATE OF parent_position_id ON directory.positions FOR EACH STATEMENT EXECUTE FUNCTION cases.refresh_exclusions_after_directory_change()',

            'ALTER TABLE cases.case_parties ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.case_parties FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.case_parties FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON cases.case_parties TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            "DELETE FROM cases.case_exclusions WHERE source IN ('reported_official', 'line_manager')",
            'DROP TRIGGER positions_refresh_exclusions ON directory.positions',
            'DROP TRIGGER officials_refresh_exclusions ON directory.officials',
            'DROP FUNCTION cases.refresh_exclusions_after_directory_change()',
            'DROP FUNCTION cases.remove_party(uuid, text, inet)',
            'DROP FUNCTION cases.add_party(uuid, uuid, uuid, inet)',
            'DROP FUNCTION cases.refresh_exclusions(uuid)',
            'DROP TABLE cases.case_parties',
            'DROP FUNCTION cases.guard_case_party()',
        ]);
    }
};
