<?php

use App\Database\OwnerMigration;

/*
| Who opens the admin panel (issue #412; ADR-0022; staff-console-map.md
| §5, §7). Module M10, Lane 1.
|
| - access.role_catalogue.admin_panel: the roles the admin panel serves:
|   administrator, auditor, DPO, translator, language reviewer, content
|   owner, Grievance Office head and shutdown deputy.
| - access.staff_admin_roles(): the signed-in staff member's admin-panel
|   roles that are in force, for an active account; empty otherwise. Each
|   admin page still checks the role it needs.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE access.role_catalogue ADD COLUMN admin_panel boolean NOT NULL DEFAULT false',
            <<<'SQL'
            UPDATE access.role_catalogue SET admin_panel = true
            WHERE role IN ('administrator', 'auditor', 'dpo', 'translator', 'language_reviewer',
                           'content_owner', 'grievance_office_head', 'shutdown_deputy')
            SQL,
            "COMMENT ON COLUMN access.role_catalogue.admin_panel IS 'The role opens the admin panel (staff-console-map.md §7; issue #412).'",

            <<<'SQL'
            CREATE FUNCTION access.staff_admin_roles() RETURNS text[]
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce(array_agg(DISTINCT r.role ORDER BY r.role), ARRAY[]::text[])
              FROM access.role_assignments r
              JOIN access.staff_users s ON s.id = r.staff_user_id
              JOIN access.role_catalogue c ON c.role = r.role
              WHERE r.staff_user_id = access.current_staff_id()
                AND s.status = 'active'
                AND c.admin_panel
                AND now() <@ tstzrange(r.valid_from, r.valid_to)
            $$
            SQL,
            "COMMENT ON FUNCTION access.staff_admin_roles() IS 'The signed-in staff member''s admin-panel roles in force, sorted; empty for none or an inactive account (issue #412).'",
            'REVOKE EXECUTE ON FUNCTION access.staff_admin_roles() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.staff_admin_roles() TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.staff_admin_roles()',
            'ALTER TABLE access.role_catalogue DROP COLUMN admin_panel',
        ]);
    }
};
