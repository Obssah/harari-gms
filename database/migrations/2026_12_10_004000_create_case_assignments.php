<?php

use App\Database\OwnerMigration;

/*
| Case assignments (issue #164; data-model.md §3.1; domain-model.md T3,
| T5, T6, T17). Module M3, Lane 2.
|
| - cases.assignments: one row per office a case was given to, with the
|   officer who accepted it. One open assignment per case.
| - Kept by triggers on cases.cases, so no transition skips it:
|   - entering assigned (T3, T17), or a new lead office while assigned
|     (T6), ends the open assignment and opens one for the lead office;
|   - T5 (assigned -> investigation) records the signed-in staff member
|     as the officer, and when.
| - Closing a case leaves its last assignment open, so a case reopened
|   by T22 goes back to the same officer (Q57).
| - office_id has no foreign key, as cases.lead_office_id has none.
| - Never deleted; accepted once and ended once. No role writes to it;
|   staff read the assignments of the cases they see.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.assignments (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                office_id uuid NOT NULL,
                officer_id uuid REFERENCES access.staff_users (id),
                assigned_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                accepted_at timestamptz,
                ended_at timestamptz,
                CONSTRAINT assignments_accepted CHECK ((officer_id IS NULL) = (accepted_at IS NULL)),
                CONSTRAINT assignments_accepted_after CHECK (accepted_at IS NULL OR accepted_at >= assigned_at),
                CONSTRAINT assignments_ended_after CHECK (ended_at IS NULL OR ended_at >= assigned_at)
            )
            SQL,
            "COMMENT ON TABLE cases.assignments IS 'One per office a case was given to (data-model.md §3.1). officer_id is set at T5. Kept by triggers on cases.cases; the open one survives closure (Q57).'",
            'CREATE INDEX assignments_case_idx ON cases.assignments (case_id)',
            'CREATE INDEX assignments_officer_idx ON cases.assignments (officer_id) WHERE ended_at IS NULL',
            'CREATE UNIQUE INDEX assignments_one_open ON cases.assignments (case_id) WHERE ended_at IS NULL',

            // Never deleted; accepted once and ended once.
            <<<'SQL'
            CREATE FUNCTION cases.guard_assignment() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'assignments are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.office_id, NEW.assigned_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.office_id, OLD.assigned_at)
                 OR OLD.ended_at IS NOT NULL
                 OR (OLD.officer_id IS NOT NULL AND (NEW.officer_id, NEW.accepted_at) IS DISTINCT FROM (OLD.officer_id, OLD.accepted_at)) THEN
                RAISE EXCEPTION 'an assignment is only accepted once and ended once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_assignment BEFORE UPDATE OR DELETE ON cases.assignments FOR EACH ROW EXECUTE FUNCTION cases.guard_assignment()',

            // T3, T6, T17: a new assignment for the lead office.
            <<<'SQL'
            CREATE FUNCTION cases.reassign() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              moment timestamptz := clock_timestamp();
            BEGIN
              UPDATE cases.assignments SET ended_at = moment WHERE case_id = NEW.id AND ended_at IS NULL;
              INSERT INTO cases.assignments (case_id, office_id, assigned_at) VALUES (NEW.id, NEW.lead_office_id, moment);
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.reassign() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER cases_reassign AFTER UPDATE OF state, lead_office_id ON cases.cases FOR EACH ROW
            WHEN (NEW.state = 'assigned' AND NEW.lead_office_id IS NOT NULL
                  AND (OLD.state <> 'assigned' OR NEW.lead_office_id IS DISTINCT FROM OLD.lead_office_id))
            EXECUTE FUNCTION cases.reassign()
            SQL,

            // T5: the signed-in staff member accepts the open assignment.
            <<<'SQL'
            CREATE FUNCTION cases.accept_assignment() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
            BEGIN
              IF actor IS NOT NULL THEN
                UPDATE cases.assignments SET officer_id = actor, accepted_at = clock_timestamp()
                WHERE case_id = NEW.id AND ended_at IS NULL;
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.accept_assignment() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER cases_accept_assignment AFTER UPDATE OF state ON cases.cases FOR EACH ROW
            WHEN (OLD.state = 'assigned' AND NEW.state = 'investigation')
            EXECUTE FUNCTION cases.accept_assignment()
            SQL,

            'ALTER TABLE cases.assignments ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.assignments FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.assignments FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = assignments.case_id))',
            'GRANT SELECT ON cases.assignments TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP TRIGGER cases_accept_assignment ON cases.cases',
            'DROP FUNCTION cases.accept_assignment()',
            'DROP TRIGGER cases_reassign ON cases.cases',
            'DROP FUNCTION cases.reassign()',
            'DROP TABLE cases.assignments',
            'DROP FUNCTION cases.guard_assignment()',
        ]);
    }
};
