<?php

use App\Database\OwnerMigration;

/*
| The parts of access (M10) that row-level security reads (data-model.md §3.7,
| §5.2). Sign-in columns, MFA and step-up grants come with the Filament
| panels (issue #47).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE access.staff_users (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                name text NOT NULL,
                email text NOT NULL UNIQUE,
                status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'disabled')),
                disabled_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK ((status = 'disabled') = (disabled_at IS NOT NULL))
            )
            SQL,
            "COMMENT ON TABLE access.staff_users IS 'No last_login_ip column: staff sign-in IPs go into the audit event (ADR-0023).'",

            <<<'SQL'
            CREATE TABLE access.role_assignments (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                staff_user_id uuid NOT NULL REFERENCES access.staff_users (id),
                role text NOT NULL,
                scope_kind text NOT NULL CHECK (scope_kind IN ('region', 'office', 'unit', 'locale', 'independent_queue')),
                scope_id uuid,
                scope_locale text CHECK (scope_locale IN ('har', 'om', 'am', 'en')),
                granted_by uuid NOT NULL REFERENCES access.staff_users (id),
                approved_by uuid NOT NULL REFERENCES access.staff_users (id),
                valid_from timestamptz NOT NULL DEFAULT now(),
                valid_to timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT role_assignments_approver_not_granter CHECK (approved_by <> granted_by),
                CHECK (valid_to IS NULL OR valid_to > valid_from),
                CHECK ((scope_kind IN ('office', 'unit')) = (scope_id IS NOT NULL)),
                CHECK ((scope_kind = 'locale') = (scope_locale IS NOT NULL))
            )
            SQL,
            "COMMENT ON TABLE access.role_assignments IS 'A joiner needs an approver other than the granter (data-model.md §3.7).'",
            'CREATE INDEX role_assignments_staff_user_id_idx ON access.role_assignments (staff_user_id)',

            <<<'SQL'
            CREATE TABLE access.staff_scopes (
                staff_user_id uuid NOT NULL REFERENCES access.staff_users (id),
                office_id uuid,
                UNIQUE NULLS NOT DISTINCT (staff_user_id, office_id)
            )
            SQL,
            "COMMENT ON TABLE access.staff_scopes IS 'Derived from role assignments for fast RLS checks. office_id NULL means a regional scope (data-model.md §5.2).'",

            // Staff read the directory of staff and roles; they change it only through actions.
            'GRANT SELECT ON access.staff_users, access.role_assignments, access.staff_scopes TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP TABLE access.staff_scopes',
            'DROP TABLE access.role_assignments',
            'DROP TABLE access.staff_users',
        ]);
    }
};
