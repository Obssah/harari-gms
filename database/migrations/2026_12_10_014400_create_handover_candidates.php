<?php

use App\Database\OwnerMigration;

/*
| Who a case can be handed to (screen C05; issue #512; Q84).
| Module M5, Lane 1.
|
| - cases.handover_candidates(case), for gms_staff: the officers whom
|   cases.hand_over_case accepts, by name. They are active staff with
|   case_officer or independent_queue_handler in force, who see the case
|   under the same rules as everyone (never an excluded person;
|   senior-official cases only for the independent queue), other than the
|   officer who has it. The caller must see the case (P0002 otherwise),
|   act as a supervisor or the independent queue handler (42501), and the
|   case must have an accepted officer (55000). It returns the id and the
|   name only: no role, office or contact.
| - It runs as SECURITY DEFINER because staff read only some of
|   access.staff_users and access.role_assignments. It is VOLATILE
|   because it sets app.staff_id to each candidate in turn, as
|   cases.hand_over_case does, and then sets it back.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION cases.handover_candidates(p_case_id uuid)
            RETURNS TABLE (staff_user_id uuid, name text)
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              c cases.cases;
              current_officer uuid;
              candidate record;
              sees boolean;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) OR c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF sla.staff_acts_as(ARRAY['supervisor', 'independent_queue_handler']) IS NULL THEN
                RAISE EXCEPTION 'only a supervisor hands a case to another officer' USING ERRCODE = 'insufficient_privilege';
              END IF;
              SELECT a.officer_id INTO current_officer FROM cases.assignments a WHERE a.case_id = c.id AND a.ended_at IS NULL;
              IF current_officer IS NULL THEN
                RAISE EXCEPTION 'no officer has accepted this case yet' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              FOR candidate IN
                SELECT u.id, u.name FROM access.staff_users u
                WHERE u.status = 'active' AND u.id <> current_officer
                  AND EXISTS (SELECT 1 FROM access.role_assignments r
                              WHERE r.staff_user_id = u.id AND r.role IN ('case_officer', 'independent_queue_handler')
                                AND now() <@ tstzrange(r.valid_from, r.valid_to))
                ORDER BY u.name, u.id
              LOOP
                -- The same rules as for everyone, for each candidate.
                PERFORM set_config('app.staff_id', candidate.id::text, true);
                sees := cases.staff_can_see(c);
                PERFORM set_config('app.staff_id', staff::text, true);
                IF sees THEN
                  staff_user_id := candidate.id;
                  name := candidate.name;
                  RETURN NEXT;
                END IF;
              END LOOP;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.handover_candidates(uuid) IS 'C05: the active officers who may accept cases and see the case, other than the one who has it, whom cases.hand_over_case accepts (Q84).'",
            'REVOKE EXECUTE ON FUNCTION cases.handover_candidates(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.handover_candidates(uuid) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.handover_candidates(uuid)',
        ]);
    }
};
