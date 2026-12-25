<?php

use App\Database\OwnerMigration;

/*
| Demo staff on a staging installation (ADR-0048; Q301). On staging only,
| `php artisan gms:demo-staff`, run with the migrator's settings, makes one
| synthetic account per staff role, and the staff sign-in page offers a
| button per account that signs in without a password or a code. The
| application refuses both on a production installation; here the
| database keeps the accounts apart and harmless:
|
| - access.staff_users.demo_key names a demo account (NULL for every real
|   one). Only the owner sets it; the address is <key>@demo.gms.invalid,
|   which no mail server delivers.
| - access.guard_demo_staff: nobody but the owner changes a demo
|   account's password, authenticator or key, and a demo account is never
|   locked (strangers share it; a lock would only shut the demo).
| - access.no_demo_administrator: a demo account never holds the role
|   administrator, however it is asked for.
| - access.create_demo_staff and access.remove_demo_staff: owner only,
|   granted to nobody. Roles are granted by the disabled "GMS demo
|   set-up" account and approved by the disabled installation account, so
|   no real person is named (the table needs two different accounts).
| - access.demo_staff_present: whether an active demo account exists, for
|   the health check that fails on production.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            "ALTER TABLE access.staff_users ADD COLUMN demo_key text CHECK (demo_key ~ '^[a-z][a-z0-9-]{1,40}$')",
            "COMMENT ON COLUMN access.staff_users.demo_key IS 'A demo account on a staging installation, made by gms:demo-staff (ADR-0048). NULL for every real account. Set by the owner only.'",
            'CREATE UNIQUE INDEX staff_users_demo_key_idx ON access.staff_users (demo_key) WHERE demo_key IS NOT NULL',

            <<<'SQL'
            CREATE FUNCTION access.guard_demo_staff() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NEW.demo_key IS DISTINCT FROM OLD.demo_key AND current_user <> 'gms_owner' THEN
                RAISE EXCEPTION 'only the owner marks a demo account' USING ERRCODE = 'insufficient_privilege';
              END IF;

              IF OLD.demo_key IS NULL THEN
                RETURN NEW;
              END IF;

              IF (NEW.password_hash IS DISTINCT FROM OLD.password_hash
                  OR NEW.app_authentication_secret_enc IS DISTINCT FROM OLD.app_authentication_secret_enc
                  OR NEW.mfa_confirmed_at IS DISTINCT FROM OLD.mfa_confirmed_at)
                 AND current_user <> 'gms_owner' THEN
                RAISE EXCEPTION 'a demo account''s password and authenticator cannot be changed'
                  USING ERRCODE = 'insufficient_privilege';
              END IF;

              -- Strangers share a demo account: wrong codes are still counted
              -- and audited, but they never lock it.
              NEW.locked_at := NULL;
              RETURN NEW;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.guard_demo_staff() IS 'ADR-0048: only the owner changes a demo account''s key, password or authenticator; a demo account is never locked.'",
            'REVOKE EXECUTE ON FUNCTION access.guard_demo_staff() FROM PUBLIC',
            // Named so that it runs before staff_users_revoke_sessions (triggers run in name order).
            'CREATE TRIGGER staff_users_demo_guard BEFORE UPDATE ON access.staff_users FOR EACH ROW EXECUTE FUNCTION access.guard_demo_staff()',

            <<<'SQL'
            CREATE FUNCTION access.no_demo_administrator() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NEW.role = 'administrator'
                 AND EXISTS (SELECT 1 FROM access.staff_users s WHERE s.id = NEW.staff_user_id AND s.demo_key IS NOT NULL) THEN
                RAISE EXCEPTION 'a demo account is never an administrator' USING ERRCODE = 'insufficient_privilege';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.no_demo_administrator() IS 'ADR-0048: a demo account never holds the role administrator.'",
            'REVOKE EXECUTE ON FUNCTION access.no_demo_administrator() FROM PUBLIC',
            'CREATE TRIGGER role_assignments_no_demo_administrator BEFORE INSERT OR UPDATE OF role, staff_user_id ON access.role_assignments FOR EACH ROW EXECUTE FUNCTION access.no_demo_administrator()',

            <<<'SQL'
            CREATE FUNCTION access.create_demo_staff(p_key text, p_name text, p_roles jsonb, p_secret_enc text)
            RETURNS TABLE (staff_id uuid, outcome text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              installer uuid;
              setup uuid;
              account access.staff_users;
              made uuid;
              result text;
              r jsonb;
              kinds text[];
              scope uuid;
              granted text[] := ARRAY[]::text[];
              made_at timestamptz := now();
            BEGIN
              IF p_key IS NULL OR p_key !~ '^[a-z][a-z0-9-]{1,40}$' THEN
                RAISE EXCEPTION 'the demo key' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_name IS NULL OR length(btrim(p_name)) = 0 OR p_secret_enc IS NULL
                 OR jsonb_typeof(p_roles) <> 'array' OR jsonb_array_length(p_roles) = 0 THEN
                RAISE EXCEPTION 'the demo account''s name, roles and authenticator' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT s.id INTO installer FROM access.staff_users s
               WHERE s.email = 'installation@gms.invalid' AND s.status = 'disabled' AND s.password_hash IS NULL;
              IF installer IS NULL THEN
                RAISE EXCEPTION 'no installation account: make the first administrator with gms:first-admin'
                  USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              SELECT s.id INTO setup FROM access.staff_users s WHERE s.email = 'demo-setup@gms.invalid';
              IF setup IS NULL THEN
                INSERT INTO access.staff_users (name, email, status, disabled_at)
                VALUES ('GMS demo set-up', 'demo-setup@gms.invalid', 'disabled', made_at)
                RETURNING id INTO setup;
              END IF;

              SELECT * INTO account FROM access.staff_users s WHERE s.demo_key = p_key FOR UPDATE;
              IF FOUND AND account.status = 'active' THEN
                RETURN QUERY SELECT account.id, 'kept'::text;
                RETURN;
              END IF;

              IF FOUND THEN
                made := account.id;
                result := 'restored';
                UPDATE access.role_assignments a SET valid_to = clock_timestamp(), updated_at = now()
                 WHERE a.staff_user_id = made AND (a.valid_to IS NULL OR a.valid_to > clock_timestamp());
                UPDATE access.staff_users s
                   SET status = 'active', disabled_at = NULL, name = p_name, failed_sign_ins = 0, locked_at = NULL,
                       app_authentication_secret_enc = p_secret_enc, mfa_confirmed_at = made_at, updated_at = made_at
                 WHERE s.id = made;
              ELSE
                IF EXISTS (SELECT 1 FROM access.staff_users s WHERE lower(s.email) = p_key || '@demo.gms.invalid') THEN
                  RAISE EXCEPTION 'that demo address has an account already' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;
                result := 'made';
                INSERT INTO access.staff_users (name, email, demo_key, app_authentication_secret_enc, mfa_confirmed_at)
                VALUES (p_name, p_key || '@demo.gms.invalid', p_key, p_secret_enc, made_at)
                RETURNING id INTO made;
              END IF;

              FOR r IN SELECT * FROM jsonb_array_elements(p_roles) LOOP
                IF r->>'role' = 'administrator' THEN
                  RAISE EXCEPTION 'a demo account is never an administrator' USING ERRCODE = 'insufficient_privilege';
                END IF;

                SELECT c.scope_kinds INTO kinds FROM access.role_catalogue c WHERE c.role = r->>'role';
                IF kinds IS NULL OR NOT (r->>'scope_kind') = ANY (kinds) THEN
                  RAISE EXCEPTION 'no such role and scope: % %', r->>'role', r->>'scope_kind' USING ERRCODE = 'invalid_parameter_value';
                END IF;

                scope := NULL;
                IF r->>'scope_kind' = 'office' THEN
                  SELECT o.id INTO scope FROM directory.offices o WHERE o.code = r->>'office';
                  IF scope IS NULL THEN
                    RAISE EXCEPTION 'no office %: run the directory seeder first', r->>'office'
                      USING ERRCODE = 'object_not_in_prerequisite_state';
                  END IF;
                END IF;

                INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, scope_locale, granted_by, approved_by, valid_from)
                VALUES (made, r->>'role', r->>'scope_kind', scope,
                        CASE WHEN r->>'scope_kind' = 'locale' THEN r->>'locale' END,
                        setup, installer, made_at);
                granted := granted || (r->>'role');
              END LOOP;

              PERFORM access.refresh_staff_scopes(made);

              PERFORM audit.append('system', NULL, NULL, 'access.demo_staff_created', NULL,
                'access.staff_users:' || made::text,
                jsonb_build_object('demo_key', p_key, 'outcome', result, 'roles', to_jsonb(granted),
                                   'granted_by', setup, 'approved_by', installer),
                NULL);

              RETURN QUERY SELECT made, result;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.create_demo_staff(text, text, jsonb, text) IS 'ADR-0048: makes, keeps or restores one demo account with its roles, granted by the demo set-up account and approved by the installation account. Never an administrator. Owner only.'",
            'REVOKE EXECUTE ON FUNCTION access.create_demo_staff(text, text, jsonb, text) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION access.remove_demo_staff() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              ended integer;
              person uuid;
            BEGIN
              UPDATE access.role_assignments a SET valid_to = clock_timestamp(), updated_at = now()
               WHERE a.staff_user_id IN (SELECT s.id FROM access.staff_users s WHERE s.demo_key IS NOT NULL)
                 AND (a.valid_to IS NULL OR a.valid_to > clock_timestamp());

              WITH gone AS (
                UPDATE access.staff_users s SET status = 'disabled', disabled_at = now(), updated_at = now()
                 WHERE s.demo_key IS NOT NULL AND s.status = 'active'
                RETURNING s.id
              )
              SELECT count(*) INTO ended FROM gone;

              FOR person IN SELECT s.id FROM access.staff_users s WHERE s.demo_key IS NOT NULL LOOP
                PERFORM access.refresh_staff_scopes(person);
              END LOOP;

              PERFORM audit.append('system', NULL, NULL, 'access.demo_staff_removed', NULL, NULL,
                jsonb_build_object('accounts', ended), NULL);

              RETURN ended;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.remove_demo_staff() IS 'ADR-0048: disables every demo account and ends its roles. Owner only.'",
            'REVOKE EXECUTE ON FUNCTION access.remove_demo_staff() FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION access.demo_staff_present() RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (SELECT 1 FROM access.staff_users s WHERE s.demo_key IS NOT NULL AND s.status = 'active')
            $$
            SQL,
            "COMMENT ON FUNCTION access.demo_staff_present() IS 'ADR-0048: whether an active demo account exists, for the health check that fails on production.'",
            'REVOKE EXECUTE ON FUNCTION access.demo_staff_present() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.demo_staff_present() TO gms_staff, gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.demo_staff_present()',
            'DROP FUNCTION access.remove_demo_staff()',
            'DROP FUNCTION access.create_demo_staff(text, text, jsonb, text)',
            'DROP TRIGGER role_assignments_no_demo_administrator ON access.role_assignments',
            'DROP FUNCTION access.no_demo_administrator()',
            'DROP TRIGGER staff_users_demo_guard ON access.staff_users',
            'DROP FUNCTION access.guard_demo_staff()',
            'DROP INDEX access.staff_users_demo_key_idx',
            'ALTER TABLE access.staff_users DROP COLUMN demo_key',
        ]);
    }
};
