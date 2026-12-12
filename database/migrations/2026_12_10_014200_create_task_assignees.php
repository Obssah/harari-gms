<?php

use App\Database\OwnerMigration;

/*
| Who may be given a task on a case (screen C05e; issue #494; Q128).
| Module M5, Lane 1.
|
| - cases.task_assignees(case), for gms_staff: the active colleagues whom
|   cases.add_case_task accepts as the assignee of a task on the case,
|   by name: staff who handle cases, with that role in force, who see the
|   case under the same rules as everyone (never an excluded person;
|   senior-official cases only for the independent queue). The caller
|   must see the case (P0002 otherwise) and handle cases (42501). It
|   returns the id and the name only: no role, office or contact.
| - It runs as SECURITY DEFINER because staff read only some of
|   access.staff_users and access.role_assignments, and it is VOLATILE
|   because it sets app.staff_id to each candidate in turn, as
|   cases.add_case_task does, and sets it back.
*/

return new class extends OwnerMigration
{
    /** The roles that add tasks and are given them (Q128), as in cases.add_case_task. */
    private const HANDLERS = "ARRAY['case_officer', 'supervisor', 'office_head', 'independent_queue_handler', 'appellate_officer']";

    public function up(): void
    {
        $this->asOwner();
        $handlers = self::HANDLERS;

        $this->run([
            <<<SQL
            CREATE FUNCTION cases.task_assignees(p_case_id uuid)
            RETURNS TABLE (staff_user_id uuid, name text)
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              staff uuid := access.current_staff_id();
              c cases.cases;
              candidate record;
              sees boolean;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) OR c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF sla.staff_acts_as({$handlers}) IS NULL THEN
                RAISE EXCEPTION 'only the staff who handle cases add tasks' USING ERRCODE = 'insufficient_privilege';
              END IF;

              FOR candidate IN
                SELECT u.id, u.name FROM access.staff_users u
                WHERE u.status = 'active'
                  AND EXISTS (SELECT 1 FROM access.role_assignments r
                              WHERE r.staff_user_id = u.id AND r.role = ANY ({$handlers})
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
            \$\$
            SQL,
            "COMMENT ON FUNCTION cases.task_assignees(uuid) IS 'C05e: the active colleagues who handle cases and see the case, whom cases.add_case_task accepts as a task''s assignee (Q128).'",
            'REVOKE EXECUTE ON FUNCTION cases.task_assignees(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.task_assignees(uuid) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.task_assignees(uuid)',
        ]);
    }
};
