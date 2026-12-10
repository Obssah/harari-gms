<?php

use App\Database\OwnerMigration;

/*
| Row-level security for staff (data-model.md §5.2; domain-model.md §5).
|
| Only the columns that row-level security reads are created here. The rest of
| cases.cases (state, filer, category, place, SLA ...) comes with the cases
| module in Phase 1B step 6.
|
| Three rules decide whether a staff member sees a case:
| 1. never a person in the case's exclusion set, whatever their role;
| 2. a senior-official case only through a valid independent-queue assignment;
| 3. otherwise a regional scope, or a scope covering the case's lead office.
| Without app.staff_id, gms_staff sees no case at all.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.cases (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                reference text NOT NULL UNIQUE,
                lead_office_id uuid,
                sensitivity text NOT NULL DEFAULT 'normal'
                    CHECK (sensitivity IN ('normal', 'sensitive', 'sea_sh', 'senior_official')),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,
            'CREATE INDEX cases_lead_office_id_idx ON cases.cases (lead_office_id)',

            <<<'SQL'
            CREATE TABLE cases.case_exclusions (
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                staff_id uuid NOT NULL REFERENCES access.staff_users (id),
                source text NOT NULL CHECK (source IN ('reported_official', 'line_manager', 'declaration', 'manual')),
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (case_id, staff_id, source)
            )
            SQL,
            "COMMENT ON TABLE cases.case_exclusions IS 'Derived from parties, declarations and the directory by cases.refresh_exclusions (data-model.md §5.2). Staff have no grant on it.'",
            'CREATE INDEX case_exclusions_staff_id_idx ON cases.case_exclusions (staff_id)',

            // SECURITY DEFINER, owned by gms_owner: it reads the exclusion and
            // scope tables, which staff cannot read directly. Every name is
            // schema-qualified and search_path is fixed, so nothing a caller
            // creates can be picked up. NULLIF: a GUC that was SET LOCAL in an
            // earlier transaction reads back as '' rather than NULL.
            <<<'SQL'
            CREATE FUNCTION cases.staff_can_see(p_case cases.cases) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT
                -- 1. never an excluded person
                NOT EXISTS (
                  SELECT 1 FROM cases.case_exclusions e
                  WHERE e.case_id = p_case.id
                    AND e.staff_id = NULLIF(current_setting('app.staff_id', true), '')::uuid)
                AND CASE
                  -- 2. senior-official cases: the independent queue only
                  WHEN p_case.sensitivity = 'senior_official' THEN EXISTS (
                    SELECT 1 FROM access.role_assignments r
                    WHERE r.staff_user_id = NULLIF(current_setting('app.staff_id', true), '')::uuid
                      AND r.scope_kind = 'independent_queue'
                      AND now() <@ tstzrange(r.valid_from, r.valid_to))
                  -- 3. otherwise a regional scope, or one covering the lead office
                  ELSE EXISTS (
                    SELECT 1 FROM access.staff_scopes s
                    WHERE s.staff_user_id = NULLIF(current_setting('app.staff_id', true), '')::uuid
                      AND (s.office_id IS NULL OR s.office_id = p_case.lead_office_id))
                END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION cases.staff_can_see(cases.cases) TO gms_staff',

            'ALTER TABLE cases.cases ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.cases FORCE ROW LEVEL SECURITY',
            'CREATE POLICY staff_read ON cases.cases FOR SELECT TO gms_staff USING (cases.staff_can_see(cases))',
            'GRANT SELECT ON cases.cases TO gms_staff',

            // No policy: only gms_owner (BYPASSRLS) and the definer function read it.
            'ALTER TABLE cases.case_exclusions ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.case_exclusions FORCE ROW LEVEL SECURITY',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.staff_can_see(cases.cases)',
            'DROP TABLE cases.case_exclusions',
            'DROP TABLE cases.cases',
        ]);
    }
};
