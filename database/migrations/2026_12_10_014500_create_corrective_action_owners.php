<?php

use App\Database\OwnerMigration;

/*
| Who may own a corrective action (screen C16; issue #516; Q115).
| Module M5, Lane 1.
|
| - cases.corrective_action_owners(office), for gms_staff: the staff whom
|   cases.open_corrective_action and cases.change_corrective_action accept
|   as the owner of an action of the office (cases.corrective_owner_ok:
|   active, with a staff role in force, and a scope that covers the
|   office), by name. The office must be active (P0002 otherwise), and
|   the caller a supervisor or office head whose scope covers it
|   (cases.corrective_action_manager, 42501). It returns the id and the
|   name only: no role or contact.
| - It runs as SECURITY DEFINER because staff read only some of
|   access.role_assignments and access.staff_scopes.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION cases.corrective_action_owners(p_office uuid)
            RETURNS TABLE (staff_user_id uuid, name text)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM directory.offices o WHERE o.id = p_office AND o.active) THEN
                RAISE EXCEPTION 'no such office' USING ERRCODE = 'P0002';
              END IF;
              PERFORM cases.corrective_action_manager(p_office);

              RETURN QUERY
                SELECT u.id, u.name FROM access.staff_users u
                WHERE cases.corrective_owner_ok(u.id, p_office)
                ORDER BY u.name, u.id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.corrective_action_owners(uuid) IS 'C16: the staff who may own a corrective action of the office, for a supervisor or office head of it (Q115).'",
            'REVOKE EXECUTE ON FUNCTION cases.corrective_action_owners(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.corrective_action_owners(uuid) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.corrective_action_owners(uuid)',
        ]);
    }
};
