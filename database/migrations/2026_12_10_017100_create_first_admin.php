<?php

use App\Database\OwnerMigration;

/*
| The first administrator (ASVS V6.3; asvs-mapping.md: "no default accounts
| (first admin created by a one-time console command)"; issue #791;
| ADR-0032; Q223). There is no seeded account and no default password: the
| operator runs `php artisan gms:first-admin` once, with the migrator's
| database settings, and the function below refuses as soon as any staff
| account exists.
|
| Every role assignment needs a granter and a different approver. The first
| one cannot have two people, so a disabled "GMS installation" account,
| which has no password and can never sign in, is the granter, and the new
| administrator is the approver (ADR-0032). Every later role goes through
| D11's request and second-administrator decision.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION access.create_first_admin(p_name text, p_email text, p_password_hash text) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              installer uuid;
              admin uuid;
              made uuid;
            BEGIN
              -- Two runs at the same time: the second waits, then finds the first's rows.
              LOCK TABLE access.staff_users IN SHARE ROW EXCLUSIVE MODE;
              IF EXISTS (SELECT 1 FROM access.staff_users) THEN
                RAISE EXCEPTION 'staff accounts exist already: the first administrator is made once'
                  USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF p_name IS NULL OR char_length(btrim(p_name)) NOT BETWEEN 1 AND 200 THEN
                RAISE EXCEPTION 'a name of 1 to 200 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_email IS NULL OR char_length(p_email) > 254 OR p_email !~ '^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$' THEN
                RAISE EXCEPTION 'an email address' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_password_hash IS NULL OR p_password_hash NOT LIKE '$argon2id$%' THEN
                RAISE EXCEPTION 'an Argon2id password hash' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              INSERT INTO access.staff_users (name, email, status, disabled_at)
              VALUES ('GMS installation', 'installation@gms.invalid', 'disabled', now())
              RETURNING id INTO installer;

              INSERT INTO access.staff_users (name, email, password_hash)
              VALUES (btrim(p_name), p_email, p_password_hash)
              RETURNING id INTO admin;

              INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from)
              VALUES (admin, 'administrator', 'region', installer, admin, now())
              RETURNING id INTO made;
              PERFORM access.refresh_staff_scopes(admin);

              PERFORM audit.append('system', NULL, NULL, 'access.first_admin_created', NULL,
                'access.staff_users:' || admin::text,
                jsonb_build_object('assignment_id', made, 'installation_account', installer),
                NULL);

              RETURN admin;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.create_first_admin(text, text, text) IS 'V6.3: the one-time first administrator, granted by the disabled installation account (ADR-0032; Q223). Owner only.'",
            'REVOKE EXECUTE ON FUNCTION access.create_first_admin(text, text, text) FROM PUBLIC',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.create_first_admin(text, text, text)',
        ]);
    }
};
