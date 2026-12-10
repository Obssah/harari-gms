# Database (Phase 1B, issue #45)

PostgreSQL 18. The roles, schemas and row-level security follow `docs/02-design/data-model.md` §5 and ADR-0003.

## Order of steps on a new cluster
1. **Roles, once per cluster.** A database administrator runs the roles script while connected to the GMS database:

   ```bash
   psql -v ON_ERROR_STOP=1 -d gms -f database/sql/roles.sql
   ```

   It is idempotent and sets no passwords. Login roles get their passwords from the operator or the key manager, never from this repository.
2. **Migrations, on every deploy.** These run as `gms_migrator`, whose sessions start as `gms_owner`:

   ```bash
   php artisan migrate --force
   ```

   Every migration extends `App\Database\OwnerMigration` and calls `$this->asOwner()`. That way `gms_owner` owns every object even where the migrations run as another role, such as a superuser in CI.

## Roles

| Role | Logs in | What it may do |
|---|---|---|
| `gms_owner` | no | Owns every schema, table and function. BYPASSRLS, so that its SECURITY DEFINER policy helpers can read the tables they check. |
| `gms_migrator` | yes | DDL only, as `gms_owner`. Member with INHERIT FALSE and SET TRUE. |
| `gms_citizen` | yes | Only the `citizen` schema. |
| `gms_staff` | yes | Case data, under forced row-level security. |
| `gms_worker` | yes | Queue workers, the sender and the scheduler. |
| `gms_report` | yes | Only `analytics`. |
| `gms_audit` | no | Writes the audit log. Runtime roles reach it with `SET ROLE`; they never inherit it. |

No runtime role is a superuser, has BYPASSRLS or can create roles, databases or schemas. PUBLIC has no right on any GMS schema, table or function.

## Staff visibility of cases
`cases.staff_can_see(case)` is the only policy on `cases.cases`. It reads the staff member from `app.staff_id`, a transaction-local setting written by the staff site per request (#47). Without it, a staff member sees nothing.

A case is visible when all of these hold:
- the staff member is not in `cases.case_exclusions` for that case, whatever the source;
- for a `senior_official` case: they hold a valid `independent_queue` role assignment;
- for any other case: they hold a regional scope, or an office scope for the case's lead office.

The function is SECURITY DEFINER, owned by `gms_owner`, with a fixed `search_path`. Row-level security is also FORCEd on every table in `cases`, so that a future table owner without BYPASSRLS stays under the policy. Only `gms_owner`, which never logs in, bypasses it.

## Scope of this step
- In: the roles, the 12 schemas and their USAGE grants, the minimal access tables (`staff_users`, `role_assignments` with approver ≠ granter, `staff_scopes`), and a minimal `cases.cases` with `case_exclusions` and the policy.
- Later, with the feature that needs it: the `citizen.*` functions (intake and tracking), the full case columns, evidence, and the audit tables and their hash chain.

## Tests
`tests/Database/` (Pest group `database`) needs a PostgreSQL connection with a superuser, because it recreates the roles and schemas before the first test:

```bash
DB_PASSWORD=gms_dev vendor/bin/pest --group=database
```

- `RolesTest` checks role attributes, ownership, the absence of PUBLIC grants, which schemas each role can use, and the audit membership.
- `RowLevelSecurityTest` checks every visibility rule above as `gms_staff`, with synthetic data.

Each test runs in a transaction that is rolled back. On PostgreSQL older than 18 the test case adds a `uuidv7()` stand-in. That is for local runs only; CI uses PostgreSQL 18.
