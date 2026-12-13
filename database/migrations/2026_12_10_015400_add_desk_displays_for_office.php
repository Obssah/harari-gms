<?php

use App\Database\OwnerMigration;

/*
| The citizen display paired with a desk, part d: the displays a clerk may
| choose before filing (ADR-0030, proposed; issue #623; Q184). Module M1,
| Lane 1.
|
| - intake.desk_displays_for_office(office): the enrolled, unretired
|   displays of the office's active walk-in points, by name, for an intake
|   clerk in force whose scope covers the office, as
|   intake.register_assisted_case decides. Anyone else gets no rows. Only
|   the id and the name, never a key, code or token.
| - After filing, intake.desk_displays_for_case still decides which display
|   the receipt may be sealed to.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION intake.desk_displays_for_office(p_office_id uuid) RETURNS TABLE (id uuid, name text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT d.id, d.name
              FROM directory.walk_in_points p
              JOIN intake.desk_displays d ON d.walk_in_point_id = p.id
              JOIN directory.offices o ON o.id = p.office_id AND o.active
              WHERE p.office_id = p_office_id
                AND p.active
                AND d.enrolled_at IS NOT NULL AND d.retired_at IS NULL
                AND access.current_staff_id() IS NOT NULL
                AND sla.staff_acts_as(ARRAY['intake_clerk']) IS NOT NULL
                AND EXISTS (SELECT 1 FROM access.staff_scopes s
                             WHERE s.staff_user_id = access.current_staff_id()
                               AND (s.office_id IS NULL OR s.office_id = p_office_id))
              ORDER BY d.name, d.id
            $$
            SQL,
            "COMMENT ON FUNCTION intake.desk_displays_for_office(uuid) IS 'C14: the active displays of an office''s walk-in points, for an intake clerk whose scope covers it, to choose before filing (ADR-0030).'",
            'REVOKE EXECUTE ON FUNCTION intake.desk_displays_for_office(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.desk_displays_for_office(uuid) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION intake.desk_displays_for_office(uuid)',
        ]);
    }
};
