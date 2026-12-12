<?php

use App\Database\OwnerMigration;

/*
| Step-up on the appeal decision, and the officers an appeal can be handed
| to (issue #504; staff-console-map.md C10 "Both: step-up"; Q59). Module
| M3, Lane 1.
|
| - T17 and T18 need step-up, as T12, T21 and T22 do (ADR-0023): the
|   grant is for case.uphold_appeal or case.dismiss_appeal on the case.
|   cases.decide_appeal checks the appeal and its reasons first, so a
|   refused decision does not spend the grant.
| - cases.appellate_candidates(case): for the Grievance Office head, the
|   eligible appellate officers (cases.appellate_eligible) a claimed appeal
|   under review can be handed to, other than the one holding it, by name.
|   cases.reassign_appeal still decides.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            "UPDATE cases.transition_rules SET needs_step_up = true WHERE code IN ('T17', 'T18')",

            <<<'SQL'
            CREATE FUNCTION cases.appellate_candidates(p_case_id uuid) RETURNS TABLE (id uuid, name text)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              holder uuid;
            BEGIN
              IF sla.staff_acts_as(ARRAY['grievance_office_head']) IS NULL THEN
                RAISE EXCEPTION 'only the Grievance Office head reassigns an appeal' USING ERRCODE = '42501';
              END IF;
              IF c.state <> 'appeal' THEN
                RAISE EXCEPTION 'only an appeal under review can be reassigned' USING ERRCODE = '55000';
              END IF;
              SELECT a.appellate_officer_id INTO holder FROM cases.appeals a WHERE a.case_id = c.id;
              IF holder IS NULL THEN
                RAISE EXCEPTION 'this appeal is not claimed yet' USING ERRCODE = '55000';
              END IF;

              RETURN QUERY
                SELECT s.id, s.name::text FROM access.staff_users s
                WHERE s.id <> holder AND cases.appellate_eligible(c, s.id)
                ORDER BY s.name, s.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.appellate_candidates(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.appellate_candidates(uuid) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.appellate_candidates(uuid)',
            "UPDATE cases.transition_rules SET needs_step_up = false WHERE code IN ('T17', 'T18')",
        ]);
    }
};
