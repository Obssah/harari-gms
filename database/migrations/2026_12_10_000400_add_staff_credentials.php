<?php

use App\Database\OwnerMigration;

/*
| Staff sign-in credentials (data-model.md §3.7 and §5.2, ADR-0023).
|
| gms_staff may read the staff directory, but may change only its own
| credentials: the UPDATE policy lets it see (and lock) every row, and its
| WITH CHECK refuses any change to a row other than the signed-in user's.
| Before sign-in, app.staff_id is empty, so no credential can change.
| Recovery codes: before sign-in a code can only be marked used, never
| restored; a new set can be written only by its owner, signed in.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION access.current_staff_id() RETURNS uuid
                LANGUAGE sql STABLE
                SET search_path = pg_catalog, pg_temp
                AS $$ SELECT NULLIF(current_setting('app.staff_id', true), '')::uuid $$
            SQL,
            "COMMENT ON FUNCTION access.current_staff_id() IS 'The signed-in staff member of this transaction (architecture.md §4.2), or NULL.'",
            'GRANT EXECUTE ON FUNCTION access.current_staff_id() TO gms_staff',

            'ALTER TABLE access.staff_users ADD COLUMN password_hash text',
            'ALTER TABLE access.staff_users ADD COLUMN app_authentication_secret_enc text',
            'ALTER TABLE access.staff_users ADD COLUMN mfa_confirmed_at timestamptz',
            "ALTER TABLE access.staff_users ADD CONSTRAINT staff_users_mfa_secret_p2 CHECK (app_authentication_secret_enc IS NULL OR app_authentication_secret_enc LIKE 'p2v1.%')",
            "COMMENT ON COLUMN access.staff_users.password_hash IS 'Argon2id. NULL until the joiner sets a password: no sign-in.'",
            "COMMENT ON COLUMN access.staff_users.app_authentication_secret_enc IS 'TOTP secret, P2 field encryption (data-model.md §7).'",

            <<<'SQL'
            CREATE TABLE access.mfa_recovery_codes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                staff_user_id uuid NOT NULL REFERENCES access.staff_users (id) ON DELETE CASCADE,
                code_hash text NOT NULL,
                used_at timestamptz
            )
            SQL,
            'CREATE INDEX mfa_recovery_codes_unused_idx ON access.mfa_recovery_codes (staff_user_id) WHERE used_at IS NULL',

            'ALTER TABLE access.staff_users ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE access.staff_users FORCE ROW LEVEL SECURITY',
            'CREATE POLICY staff_read ON access.staff_users FOR SELECT TO gms_staff USING (true)',
            'CREATE POLICY own_credentials ON access.staff_users FOR UPDATE TO gms_staff USING (true) WITH CHECK (id = access.current_staff_id())',
            'GRANT UPDATE (password_hash, app_authentication_secret_enc, mfa_confirmed_at, updated_at) ON access.staff_users TO gms_staff',

            'ALTER TABLE access.mfa_recovery_codes ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE access.mfa_recovery_codes FORCE ROW LEVEL SECURITY',
            'CREATE POLICY staff_read ON access.mfa_recovery_codes FOR SELECT TO gms_staff USING (true)',
            'CREATE POLICY mark_used ON access.mfa_recovery_codes FOR UPDATE TO gms_staff USING (used_at IS NULL) WITH CHECK (used_at IS NOT NULL)',
            'CREATE POLICY own_insert ON access.mfa_recovery_codes FOR INSERT TO gms_staff WITH CHECK (staff_user_id = access.current_staff_id())',
            'CREATE POLICY own_delete ON access.mfa_recovery_codes FOR DELETE TO gms_staff USING (staff_user_id = access.current_staff_id())',
            'GRANT SELECT, INSERT, DELETE ON access.mfa_recovery_codes TO gms_staff',
            'GRANT UPDATE (used_at) ON access.mfa_recovery_codes TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP TABLE access.mfa_recovery_codes',
            'DROP POLICY own_credentials ON access.staff_users',
            'DROP POLICY staff_read ON access.staff_users',
            'ALTER TABLE access.staff_users NO FORCE ROW LEVEL SECURITY',
            'ALTER TABLE access.staff_users DISABLE ROW LEVEL SECURITY',
            'REVOKE UPDATE (password_hash, app_authentication_secret_enc, mfa_confirmed_at, updated_at) ON access.staff_users FROM gms_staff',
            'ALTER TABLE access.staff_users DROP CONSTRAINT staff_users_mfa_secret_p2',
            'ALTER TABLE access.staff_users DROP COLUMN mfa_confirmed_at',
            'ALTER TABLE access.staff_users DROP COLUMN app_authentication_secret_enc',
            'ALTER TABLE access.staff_users DROP COLUMN password_hash',
            'DROP FUNCTION access.current_staff_id()',
        ]);
    }
};
