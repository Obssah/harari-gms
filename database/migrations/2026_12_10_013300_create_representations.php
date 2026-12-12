<?php

use App\Database\OwnerMigration;

/*
| The represented person's consent (issue #392; domain-model.md §4.1;
| data-model.md §3; screen A06; Q155). Module M2.
|
| - identity.representations: one row per case filed by a representative,
|   made by the database when the case is filed (any channel), and
|   backfilled for cases filed before. The representative is the case's
|   filer, so the row does not copy them. The consent starts not recorded;
|   once recorded (when, how, by whom) it is never changed, and a row is
|   never deleted.
| - cases.record_representation_consent(case, how, ip), for gms_staff: the
|   staff who handle cases, on a case they can see. Audited as
|   representation.consent_recorded with only how.
| - cases.case_representation(case), for gms_staff: the row of a case they
|   can see, or nothing when the case was not filed by a representative.
| - No role reads the table directly.
*/

return new class extends OwnerMigration
{
    /** The roles that record consent: those that write internal notes (Q63, Q155). */
    private const WRITERS = "ARRAY['case_officer', 'supervisor', 'office_head', 'triage_officer', 'independent_queue_handler', 'appellate_officer', 'grievance_office_head']";

    public function up(): void
    {
        $this->asOwner();
        $writers = self::WRITERS;

        $this->run([
            <<<'SQL'
            CREATE TABLE identity.representations (
                case_id uuid PRIMARY KEY REFERENCES cases.cases (id),
                consent_recorded_at timestamptz,
                consent_how text CHECK (consent_how IN ('in_person', 'phone', 'letter')),
                consent_recorded_by uuid REFERENCES access.staff_users (id),
                consent_recorded_role text,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT representations_consent_whole CHECK (
                    (consent_recorded_at IS NULL) = (consent_how IS NULL)
                    AND (consent_recorded_at IS NULL) = (consent_recorded_by IS NULL)
                    AND (consent_recorded_at IS NULL) = (consent_recorded_role IS NULL))
            )
            SQL,
            "COMMENT ON TABLE identity.representations IS 'A case filed by a representative, and the represented person''s consent once staff record it (domain-model.md §4.1; Q155). The represented person''s name is in the vault.'",

            <<<'SQL'
            CREATE FUNCTION identity.guard_representation() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'representations are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.case_id, NEW.created_at) IS DISTINCT FROM (OLD.case_id, OLD.created_at)
                 OR OLD.consent_recorded_at IS NOT NULL THEN
                RAISE EXCEPTION 'a recorded consent is never changed' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_representation BEFORE UPDATE OR DELETE ON identity.representations FOR EACH ROW EXECUTE FUNCTION identity.guard_representation()',

            <<<'SQL'
            CREATE FUNCTION identity.representation_filed() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              INSERT INTO identity.representations (case_id) VALUES (NEW.id);
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.representation_filed() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER representation_filed AFTER INSERT ON cases.cases FOR EACH ROW
            WHEN (NEW.filed_by = 'representative')
            EXECUTE FUNCTION identity.representation_filed()
            SQL,

            "INSERT INTO identity.representations (case_id, created_at) SELECT id, created_at FROM cases.cases WHERE filed_by = 'representative'",

            <<<SQL
            CREATE FUNCTION cases.record_representation_consent(p_case_id uuid, p_how text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor_role text := sla.staff_acts_as({$writers});
              r identity.representations;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only the staff who handle cases record consent' USING ERRCODE = '42501';
              END IF;
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              IF p_how IS NULL OR p_how NOT IN ('in_person', 'phone', 'letter') THEN
                RAISE EXCEPTION 'say how the consent was given' USING ERRCODE = '22023';
              END IF;

              SELECT * INTO r FROM identity.representations WHERE case_id = c.id FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'this case was not filed by a representative' USING ERRCODE = '55000';
              END IF;
              IF r.consent_recorded_at IS NOT NULL THEN
                RAISE EXCEPTION 'the consent is already recorded' USING ERRCODE = '55000';
              END IF;

              UPDATE identity.representations
              SET consent_recorded_at = clock_timestamp(), consent_how = p_how,
                  consent_recorded_by = access.current_staff_id(), consent_recorded_role = actor_role
              WHERE case_id = c.id;

              PERFORM audit.append('staff', access.current_staff_id(), actor_role, 'representation.consent_recorded', c.id,
                'identity.representations:' || c.id::text, jsonb_build_object('how', p_how), p_source_ip);
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.record_representation_consent(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.record_representation_consent(uuid, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.case_representation(p_case_id uuid)
            RETURNS TABLE (consent_recorded_at timestamptz, consent_how text)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
            BEGIN
              RETURN QUERY
                SELECT r.consent_recorded_at, r.consent_how FROM identity.representations r WHERE r.case_id = c.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.case_representation(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.case_representation(uuid) TO gms_staff',

            'ALTER TABLE identity.representations ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.representations FORCE ROW LEVEL SECURITY',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.case_representation(uuid)',
            'DROP FUNCTION cases.record_representation_consent(uuid, text, inet)',
            'DROP TRIGGER representation_filed ON cases.cases',
            'DROP FUNCTION identity.representation_filed()',
            'DROP TABLE identity.representations',
            'DROP FUNCTION identity.guard_representation()',
        ]);
    }
};
