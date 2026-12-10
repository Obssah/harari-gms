<?php

use App\Database\OwnerMigration;

/*
| Staff lockout and session revocation (ADR-0023; threat model TM-4.1,
| TM-4.4; issue #47, second half).
|
| - Lockout: consecutive failed sign-ins (password or second factor) are
|   counted per account. At the limit the account locks, and only an
|   administrator, never the person themselves, can unlock it. The limit
|   is Q41's working assumption: 10.
| - Revocation: sessions_valid_after moves to now() when the account's
|   roles change, or when it is locked or disabled. The staff site ends any
|   session that started before it.
|
| Staff change none of these columns directly. Three SECURITY DEFINER
| functions do, each checking who is calling.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            ALTER TABLE access.staff_users
                ADD COLUMN failed_sign_ins integer NOT NULL DEFAULT 0 CHECK (failed_sign_ins >= 0),
                ADD COLUMN locked_at timestamptz,
                ADD COLUMN sessions_valid_after timestamptz NOT NULL DEFAULT now()
            SQL,
            "COMMENT ON COLUMN access.staff_users.failed_sign_ins IS 'Consecutive failed sign-ins (password or second factor). Reset by a successful sign-in or an unlock.'",
            "COMMENT ON COLUMN access.staff_users.locked_at IS 'Set at access.sign_in_failure_limit() failures. Cleared only by access.unlock_staff (an administrator, not the person).'",
            "COMMENT ON COLUMN access.staff_users.sessions_valid_after IS 'Sessions that started before this are ended (ADR-0023): role change, lock, disable.'",

            <<<'SQL'
            CREATE FUNCTION access.sign_in_failure_limit() RETURNS integer
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$ SELECT 10 $$
            SQL,
            "COMMENT ON FUNCTION access.sign_in_failure_limit() IS 'Q41 working assumption. Changed by a migration, never at runtime.'",
            'GRANT EXECUTE ON FUNCTION access.sign_in_failure_limit() TO gms_staff',

            // Revocation follows from the row itself, so no caller can forget it.
            <<<'SQL'
            CREATE FUNCTION access.revoke_sessions_on_change() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF (NEW.locked_at IS NOT NULL AND OLD.locked_at IS NULL)
                 OR (NEW.status = 'disabled' AND OLD.status <> 'disabled') THEN
                NEW.sessions_valid_after := clock_timestamp();
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER staff_users_revoke_sessions BEFORE UPDATE ON access.staff_users FOR EACH ROW EXECUTE FUNCTION access.revoke_sessions_on_change()',

            // SECURITY DEFINER: whoever changes a role assignment (an action
            // under its own grants) also ends that person's sessions.
            <<<'SQL'
            CREATE FUNCTION access.revoke_sessions_on_role_change() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE access.staff_users SET sessions_valid_after = clock_timestamp()
              WHERE id IN (
                CASE WHEN TG_OP <> 'INSERT' THEN OLD.staff_user_id END,
                CASE WHEN TG_OP <> 'DELETE' THEN NEW.staff_user_id END);
              RETURN NULL;
            END
            $$
            SQL,
            'CREATE TRIGGER role_assignments_revoke_sessions AFTER INSERT OR UPDATE OR DELETE ON access.role_assignments FOR EACH ROW EXECUTE FUNCTION access.revoke_sessions_on_role_change()',

            // Called inside the sign-in timebox for a known account, before
            // anyone is signed in. Returns true when this failure locked it.
            <<<'SQL'
            CREATE FUNCTION access.sign_in_failed(p_staff_id uuid) RETURNS boolean
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              WITH counted AS (
                UPDATE access.staff_users
                SET failed_sign_ins = failed_sign_ins + 1,
                    locked_at = CASE
                      WHEN locked_at IS NULL AND failed_sign_ins + 1 >= access.sign_in_failure_limit() THEN now()
                      ELSE locked_at END
                WHERE id = p_staff_id
                RETURNING locked_at, failed_sign_ins
              )
              SELECT coalesce(bool_or(locked_at = now() AND failed_sign_ins = access.sign_in_failure_limit()), false)
              FROM counted
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION access.sign_in_failed(uuid) TO gms_staff',

            // Only for the person signing in, inside their own RLS context,
            // and never for a locked account.
            <<<'SQL'
            CREATE FUNCTION access.sign_in_succeeded() RETURNS void
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              UPDATE access.staff_users SET failed_sign_ins = 0
              WHERE id = access.current_staff_id() AND locked_at IS NULL
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION access.sign_in_succeeded() TO gms_staff',

            // An administrator with a valid role assignment, and never the
            // person themselves (ADR-0023). Raises rather than doing nothing,
            // so the action cannot report an unlock that did not happen.
            <<<'SQL'
            CREATE FUNCTION access.unlock_staff(p_staff_id uuid) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              caller uuid := access.current_staff_id();
            BEGIN
              IF caller IS NULL OR caller = p_staff_id OR NOT EXISTS (
                SELECT 1 FROM access.role_assignments r
                WHERE r.staff_user_id = caller
                  AND r.role = 'administrator'
                  AND now() <@ tstzrange(r.valid_from, r.valid_to)) THEN
                RAISE EXCEPTION 'only another administrator can unlock a staff account'
                  USING ERRCODE = 'insufficient_privilege';
              END IF;

              UPDATE access.staff_users
              SET locked_at = NULL, failed_sign_ins = 0
              WHERE id = p_staff_id AND locked_at IS NOT NULL;

              IF NOT FOUND THEN
                RAISE EXCEPTION 'staff account is not locked' USING ERRCODE = 'no_data_found';
              END IF;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION access.unlock_staff(uuid) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.unlock_staff(uuid)',
            'DROP FUNCTION access.sign_in_succeeded()',
            'DROP FUNCTION access.sign_in_failed(uuid)',
            'DROP TRIGGER role_assignments_revoke_sessions ON access.role_assignments',
            'DROP FUNCTION access.revoke_sessions_on_role_change()',
            'DROP TRIGGER staff_users_revoke_sessions ON access.staff_users',
            'DROP FUNCTION access.revoke_sessions_on_change()',
            'DROP FUNCTION access.sign_in_failure_limit()',
            'ALTER TABLE access.staff_users DROP COLUMN sessions_valid_after, DROP COLUMN locked_at, DROP COLUMN failed_sign_ins',
        ]);
    }
};
