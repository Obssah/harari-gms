-- Harari GMS: database roles (data-model.md §5.1, ADR-0003).
--
-- Run once per PostgreSQL cluster, by a database administrator, while
-- connected to the GMS database:
--
--     psql -v ON_ERROR_STOP=1 -d gms -f database/sql/roles.sql
--
-- It is idempotent: running it again changes nothing. It sets no passwords.
-- Login roles get their passwords from the operator (\password), from the
-- key manager, never from this repository.
--
-- Rules (data-model.md §5.1):
-- - gms_owner owns every schema, table and function, and never logs in.
-- - No runtime role owns anything, has BYPASSRLS, or can create roles,
--   databases or schemas. So no runtime role can bypass row-level security.
-- - Each Laravel connection uses exactly one runtime role (ADR-0020).

DO $roles$
DECLARE
    r record;
BEGIN
    FOR r IN
        SELECT * FROM (VALUES
            -- role,         login, comment
            ('gms_owner',    false, 'Owns every GMS schema, table and function. Never logs in. BYPASSRLS so that its SECURITY DEFINER policy helpers can read the tables they check.'),
            ('gms_migrator', true,  'Deploy step only. Runs DDL as gms_owner (its sessions start with role gms_owner).'),
            ('gms_citizen',  true,  'Citizen site and /api/v1. Only the citizen schema (data-model.md §5.3).'),
            ('gms_staff',    true,  'Staff site (Filament). Case data under row-level security (data-model.md §5.2).'),
            ('gms_worker',   true,  'Queue workers, the sender and the scheduler.'),
            ('gms_report',   true,  'Dashboards and open data. analytics only.'),
            ('gms_audit',    false, 'The audit writer, reached with SET ROLE inside a transaction. INSERT on audit.events only.')
        ) AS t(role, login, comment)
    LOOP
        IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = r.role) THEN
            EXECUTE format('CREATE ROLE %I NOINHERIT', r.role);
        END IF;

        EXECUTE format(
            'ALTER ROLE %I %s NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION %s',
            r.role,
            CASE WHEN r.login THEN 'LOGIN' ELSE 'NOLOGIN' END,
            CASE WHEN r.role = 'gms_owner' THEN 'BYPASSRLS' ELSE 'NOBYPASSRLS' END
        );
        EXECUTE format('COMMENT ON ROLE %I IS %L', r.role, r.comment);
    END LOOP;

    -- The migrator may become the owner, and does so by default.
    IF NOT EXISTS (
        SELECT FROM pg_auth_members m
        JOIN pg_roles g ON g.oid = m.roleid
        JOIN pg_roles u ON u.oid = m.member
        WHERE g.rolname = 'gms_owner' AND u.rolname = 'gms_migrator'
    ) THEN
        GRANT gms_owner TO gms_migrator WITH INHERIT FALSE, SET TRUE;
    END IF;
    ALTER ROLE gms_migrator SET role = 'gms_owner';

    -- The runtime roles may switch to the audit writer inside a transaction,
    -- without inheriting its rights (architecture.md §7.1).
    FOR r IN SELECT unnest(ARRAY['gms_citizen', 'gms_staff', 'gms_worker']) AS role LOOP
        IF NOT EXISTS (
            SELECT FROM pg_auth_members m
            JOIN pg_roles g ON g.oid = m.roleid
            JOIN pg_roles u ON u.oid = m.member
            WHERE g.rolname = 'gms_audit' AND u.rolname = r.role
        ) THEN
            EXECUTE format('GRANT gms_audit TO %I WITH INHERIT FALSE, SET TRUE', r.role);
        END IF;
    END LOOP;

    -- The database itself: only the GMS roles connect; only the owner creates schemas.
    EXECUTE format('REVOKE ALL ON DATABASE %I FROM PUBLIC', current_database());
    EXECUTE format('GRANT CONNECT, CREATE ON DATABASE %I TO gms_owner', current_database());
    EXECUTE format(
        'GRANT CONNECT ON DATABASE %I TO gms_migrator, gms_citizen, gms_staff, gms_worker, gms_report',
        current_database()
    );
END
$roles$;

-- Nobody but the owner may create objects in the public schema (the default
-- since PostgreSQL 15, repeated here so it holds on any cluster). The owner
-- needs it for Laravel's own `migrations` table.
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE, CREATE ON SCHEMA public TO gms_owner;

-- Statement timeouts for the login roles of the two sites (threat model §8;
-- issue #739; Q204, working values). They apply to each new connection of
-- the role, so a runaway query from a page or the citizen API is cancelled
-- and a transaction left open is ended. The worker and the report role have
-- none: their nightly jobs and exports may read for longer. The staff case
-- search sets its own, shorter one (config gms.search.timeout_ms).
ALTER ROLE gms_staff SET statement_timeout = '30s';
ALTER ROLE gms_staff SET idle_in_transaction_session_timeout = '60s';
ALTER ROLE gms_citizen SET statement_timeout = '15s';
ALTER ROLE gms_citizen SET idle_in_transaction_session_timeout = '30s';
