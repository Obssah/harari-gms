<?php

use App\Database\OwnerMigration;

/*
| Exclusions follow a case's descendants, and are re-checked nightly
| (issue #665; threat model §6.8, TM-5.3 and §11 item 6; domain-model.md
| §5; Q188). Module M3, Lane 1.
|
| - cases.case_descent: the edges from a case to the cases made from it.
|   A split part comes from the case it was split off (case_links kind
|   split_from), and a retaliation follow-up from the case whose check-in
|   was answered yes (retaliation_checkins.follow_up_case_id). Neither
|   edge is ever removed.
| - cases.expected_exclusions(case): the reported_official, line_manager
|   and declaration exclusions the case should hold. They are derived, as
|   before, from the parties and case declarations of the case, and now
|   also from those of every case it descends from. Until now a split part
|   or a follow-up held a copy made when it was created, which no later
|   change reached: a new line manager of the original's official could
|   see the follow-up, and naming a party on a part dropped the copy.
| - cases.sync_exclusions(case): brings one case's derived rows into line
|   with what is expected, and says how many were missing and how many
|   were extra. Manual rows are left alone.
| - cases.refresh_exclusions(case) now syncs the case and every case
|   descended from it. Every caller (parties, declarations, the directory
|   triggers) so reaches the descendants too.
| - A case declaration also reaches the declared case's descendants at
|   once, by a trigger. The declared case itself is still written by
|   cases.declare_conflict.
| - cases.check_exclusions(), for gms_worker, nightly: syncs every case,
|   writes a case.exclusions_repaired audit event (counts only, no names
|   and no case id, so the case's own audit trail does not show it) for
|   each case that drifted, and records the run in cases.exclusion_checks.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE VIEW cases.case_descent (child_id, parent_id) AS
              SELECT l.case_id, l.linked_case_id FROM cases.case_links l WHERE l.kind = 'split_from'
              UNION ALL
              SELECT r.follow_up_case_id, r.case_id FROM cases.retaliation_checkins r WHERE r.follow_up_case_id IS NOT NULL
            SQL,
            "COMMENT ON VIEW cases.case_descent IS 'A case (child) made from another (parent): a split part, or a retaliation follow-up. Its exclusions follow the parent (Q188).'",
            'REVOKE ALL ON cases.case_descent FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION cases.case_descendants(p_case_id uuid) RETURNS TABLE (id uuid)
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              WITH RECURSIVE down (id) AS (
                SELECT p_case_id
                UNION
                SELECT d.child_id FROM down JOIN cases.case_descent d ON d.parent_id = down.id
              )
              SELECT id FROM down
            $$
            SQL,
            "COMMENT ON FUNCTION cases.case_descendants(uuid) IS 'The case and every case made from it, at any depth (Q188).'",
            'REVOKE EXECUTE ON FUNCTION cases.case_descendants(uuid) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION cases.expected_exclusions(p_case_id uuid) RETURNS TABLE (staff_id uuid, source text)
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              WITH RECURSIVE up (id) AS (
                SELECT p_case_id
                UNION
                SELECT d.parent_id FROM up JOIN cases.case_descent d ON d.child_id = up.id
              )
              SELECT o.staff_user_id, 'reported_official'
              FROM cases.case_parties p
              JOIN directory.officials o ON o.id = p.official_id
              WHERE p.case_id IN (SELECT id FROM up) AND p.removed_at IS NULL AND o.staff_user_id IS NOT NULL
              UNION
              SELECT m.staff_user_id, 'line_manager'
              FROM cases.case_parties p
              JOIN directory.officials o ON o.id = p.official_id
              JOIN directory.positions pos ON pos.id = o.position_id
              JOIN directory.officials m ON m.position_id = pos.parent_position_id
              WHERE p.case_id IN (SELECT id FROM up) AND p.removed_at IS NULL AND m.staff_user_id IS NOT NULL
              UNION
              SELECT d.staff_id, 'declaration'
              FROM cases.conflict_declarations d
              WHERE d.case_id IN (SELECT id FROM up) AND d.cleared_at IS NULL
              UNION
              SELECT d.staff_id, 'declaration'
              FROM cases.case_parties p
              JOIN cases.conflict_declarations d ON d.official_id = p.official_id
              WHERE p.case_id IN (SELECT id FROM up) AND p.removed_at IS NULL AND d.cleared_at IS NULL
            $$
            SQL,
            "COMMENT ON FUNCTION cases.expected_exclusions(uuid) IS 'The reported_official, line_manager and declaration exclusions a case should hold: from its own parties and declarations and those of every case it descends from (domain-model.md §5; Q35; Q81; Q82; Q188).'",
            'REVOKE EXECUTE ON FUNCTION cases.expected_exclusions(uuid) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION cases.sync_exclusions(p_case_id uuid, OUT missing integer, OUT extra integer)
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              DELETE FROM cases.case_exclusions e
              WHERE e.case_id = p_case_id AND e.source IN ('reported_official', 'line_manager', 'declaration')
                AND (e.staff_id, e.source) NOT IN (SELECT x.staff_id, x.source FROM cases.expected_exclusions(p_case_id) x);
              GET DIAGNOSTICS extra = ROW_COUNT;
              INSERT INTO cases.case_exclusions (case_id, staff_id, source)
              SELECT p_case_id, x.staff_id, x.source FROM cases.expected_exclusions(p_case_id) x
              ON CONFLICT (case_id, staff_id, source) DO NOTHING;
              GET DIAGNOSTICS missing = ROW_COUNT;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.sync_exclusions(uuid) IS 'Brings one case''s derived exclusions into line with cases.expected_exclusions; returns how many were missing and how many were extra. Leaves manual rows alone (Q188).'",
            'REVOKE EXECUTE ON FUNCTION cases.sync_exclusions(uuid) FROM PUBLIC',

            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.refresh_exclusions(p_case_id uuid) RETURNS void
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM cases.sync_exclusions(d.id) FROM cases.case_descendants(p_case_id) d;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.refresh_exclusions(uuid) IS 'Derives the reported_official, line_manager and declaration exclusions of a case and of every case made from it (domain-model.md §5; Q35; Q81; Q82; Q188). Leaves manual rows alone.'",

            <<<'SQL'
            CREATE FUNCTION cases.refresh_descendant_exclusions() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM cases.sync_exclusions(d.id) FROM cases.case_descendants(NEW.case_id) d WHERE d.id <> NEW.case_id;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.refresh_descendant_exclusions() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER conflict_declarations_reach_descendants AFTER INSERT ON cases.conflict_declarations
            FOR EACH ROW WHEN (NEW.case_id IS NOT NULL) EXECUTE FUNCTION cases.refresh_descendant_exclusions()
            SQL,

            <<<'SQL'
            CREATE TABLE cases.exclusion_checks (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                checked_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                cases_checked integer NOT NULL CHECK (cases_checked >= 0),
                cases_repaired integer NOT NULL CHECK (cases_repaired BETWEEN 0 AND cases_checked),
                missing integer NOT NULL CHECK (missing >= 0),
                extra integer NOT NULL CHECK (extra >= 0)
            )
            SQL,
            "COMMENT ON TABLE cases.exclusion_checks IS 'Each nightly exclusion re-check: how many cases it checked and repaired, and how many rows were missing or extra (threat model §6.8; Q188). Counts only.'",
            'ALTER TABLE cases.exclusion_checks ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.exclusion_checks FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE FUNCTION cases.check_exclusions(OUT cases_checked integer, OUT cases_repaired integer, OUT missing integer, OUT extra integer)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c uuid;
              s record;
            BEGIN
              cases_checked := 0;
              cases_repaired := 0;
              missing := 0;
              extra := 0;
              FOR c IN SELECT id FROM cases.cases ORDER BY id LOOP
                SELECT * INTO s FROM cases.sync_exclusions(c);
                cases_checked := cases_checked + 1;
                IF s.missing + s.extra > 0 THEN
                  cases_repaired := cases_repaired + 1;
                  missing := missing + s.missing;
                  extra := extra + s.extra;
                  PERFORM audit.append('system', NULL, NULL, 'case.exclusions_repaired', NULL, 'cases.cases:' || c::text,
                    jsonb_build_object('missing', s.missing, 'extra', s.extra), NULL);
                END IF;
              END LOOP;
              INSERT INTO cases.exclusion_checks (cases_checked, cases_repaired, missing, extra)
              VALUES (cases_checked, cases_repaired, missing, extra);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.check_exclusions() IS 'Nightly on the worker: re-derives every case''s exclusions, repairs and audits any drift, and records the run (threat model §6.8; Q188).'",
            'REVOKE EXECUTE ON FUNCTION cases.check_exclusions() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.check_exclusions() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.check_exclusions()',
            'DROP TABLE cases.exclusion_checks',
            'DROP TRIGGER conflict_declarations_reach_descendants ON cases.conflict_declarations',
            'DROP FUNCTION cases.refresh_descendant_exclusions()',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.refresh_exclusions(p_case_id uuid) RETURNS void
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
                UNION
                SELECT DISTINCT d.staff_id, 'declaration'
                FROM cases.conflict_declarations d
                WHERE d.case_id = p_case_id AND d.cleared_at IS NULL
                UNION
                SELECT DISTINCT d.staff_id, 'declaration'
                FROM cases.case_parties p
                JOIN cases.conflict_declarations d ON d.official_id = p.official_id
                WHERE p.case_id = p_case_id AND p.removed_at IS NULL AND d.cleared_at IS NULL
              ),
              gone AS (
                DELETE FROM cases.case_exclusions e
                WHERE e.case_id = p_case_id AND e.source IN ('reported_official', 'line_manager', 'declaration')
                  AND NOT EXISTS (SELECT 1 FROM derived d WHERE d.staff_id = e.staff_id AND d.source = e.source)
              )
              INSERT INTO cases.case_exclusions (case_id, staff_id, source)
              SELECT p_case_id, d.staff_id, d.source FROM derived d
              ON CONFLICT (case_id, staff_id, source) DO NOTHING
            $$
            SQL,
            "COMMENT ON FUNCTION cases.refresh_exclusions(uuid) IS 'Derives the reported_official, line_manager and declaration exclusions of a case (domain-model.md §5; Q35; Q81; Q82). Leaves manual rows alone.'",
            'DROP FUNCTION cases.sync_exclusions(uuid)',
            'DROP FUNCTION cases.expected_exclusions(uuid)',
            'DROP FUNCTION cases.case_descendants(uuid)',
            'DROP VIEW cases.case_descent',
        ]);
    }
};
