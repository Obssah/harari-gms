<?php

use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

/*
| The "cannot" tests for the database roles (data-model.md §5.1, §11; ADR-0003).
*/

it('gives no runtime role superuser, BYPASSRLS or the right to create roles or databases', function () {
    $roles = DB::select(
        'SELECT rolname FROM pg_roles WHERE rolname = ANY (?) AND (rolsuper OR rolbypassrls OR rolcreaterole OR rolcreatedb) ORDER BY 1',
        ['{'.implode(',', DatabaseTestCase::RUNTIME_ROLES).'}'],
    );

    expect($roles)->toBe([]);
});

it('lets only gms_owner bypass row-level security, and gms_owner cannot log in', function () {
    $owner = DB::selectOne("SELECT rolcanlogin, rolbypassrls FROM pg_roles WHERE rolname = 'gms_owner'");

    expect($owner->rolcanlogin)->toBeFalse()
        ->and($owner->rolbypassrls)->toBeTrue();
});

it('makes gms_owner own every GMS schema, table, view, sequence and function', function () {
    $schemas = '{'.implode(',', DatabaseTestCase::GMS_SCHEMAS).'}';

    $notOwned = DB::select(<<<'SQL'
        SELECT n.nspname AS schema, NULL AS object FROM pg_namespace n
        WHERE n.nspname = ANY (?) AND pg_get_userbyid(n.nspowner) <> 'gms_owner'
        UNION ALL
        SELECT n.nspname, c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = ANY (?) AND pg_get_userbyid(c.relowner) <> 'gms_owner'
        UNION ALL
        SELECT n.nspname, p.proname FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
        WHERE n.nspname = ANY (?) AND pg_get_userbyid(p.proowner) <> 'gms_owner'
        SQL, [$schemas, $schemas, $schemas]);

    expect($notOwned)->toBe([]);
});

it('grants no right on any GMS schema, table or function to PUBLIC', function () {
    $schemas = '{'.implode(',', DatabaseTestCase::GMS_SCHEMAS).'}';

    $public = DB::select(<<<'SQL'
        SELECT n.nspname, NULL AS object FROM pg_namespace n
        WHERE n.nspname = ANY (?) AND has_schema_privilege('public', n.oid, 'USAGE')
        UNION ALL
        SELECT n.nspname, c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace,
             aclexplode(COALESCE(c.relacl, acldefault('r', c.relowner))) a
        WHERE n.nspname = ANY (?) AND a.grantee = 0
        UNION ALL
        SELECT n.nspname, p.proname FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace,
             aclexplode(COALESCE(p.proacl, acldefault('f', p.proowner))) a
        WHERE n.nspname = ANY (?) AND a.grantee = 0
        SQL, [$schemas, $schemas, $schemas]);

    expect($public)->toBe([]);
});

it('turns row-level security on, and forced, for every table in cases', function () {
    $tables = DB::select(<<<'SQL'
        SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'cases' AND c.relkind = 'r' AND NOT (c.relrowsecurity AND c.relforcerowsecurity)
        SQL);

    expect($tables)->toBe([]);
});

it('keeps the citizen role out of every schema except citizen (data-model.md §5.3)', function (string $schema) {
    $usage = DB::scalar('SELECT has_schema_privilege(?, ?, ?)', ['gms_citizen', $schema, 'USAGE']);

    expect($usage)->toBe($schema === 'citizen');
})->with(DatabaseTestCase::GMS_SCHEMAS);

it('gives the report role analytics only', function (string $schema) {
    $usage = DB::scalar('SELECT has_schema_privilege(?, ?, ?)', ['gms_report', $schema, 'USAGE']);

    expect($usage)->toBe($schema === 'analytics');
})->with(DatabaseTestCase::GMS_SCHEMAS);

it('denies the citizen role any direct read of cases or staff data', function (string $table) {
    expect($this->asRole('gms_citizen', null, fn () => $this->isDenied(
        fn () => DB::select("SELECT * FROM {$table}")
    )))->toBeTrue();
})->with(['cases.cases', 'cases.case_exclusions', 'access.staff_users', 'access.role_assignments']);

it('denies staff any read of the exclusion set and any write to cases', function () {
    $this->case('GMS-2019-000001', null);

    expect($this->asRole('gms_staff', null, fn () => $this->isDenied(
        fn () => DB::select('SELECT * FROM cases.case_exclusions')
    )))->toBeTrue()
        ->and($this->asRole('gms_staff', null, fn () => $this->isDenied(
            fn () => DB::insert("INSERT INTO cases.cases (reference) VALUES ('GMS-2019-000002')")
        )))->toBeTrue()
        ->and($this->asRole('gms_staff', null, fn () => $this->isDenied(
            fn () => DB::update("UPDATE cases.cases SET sensitivity = 'normal'")
        )))->toBeTrue();
});

it('lets runtime roles become the audit writer without inheriting its rights', function (string $role) {
    $membership = DB::selectOne(<<<'SQL'
        SELECT m.inherit_option, m.set_option FROM pg_auth_members m
        WHERE m.roleid = 'gms_audit'::regrole AND m.member = ?::regrole
        SQL, [$role]);

    expect($membership->inherit_option)->toBeFalse()
        ->and($membership->set_option)->toBeTrue();
})->with(['gms_citizen', 'gms_staff', 'gms_worker']);

it('gives the two sites a statement timeout and ends their idle transactions, and leaves the worker and report roles without one (Q204)', function () {
    $settings = fn (string $role): array => (array) json_decode((string) DB::scalar(<<<'SQL'
        SELECT coalesce(json_agg(c ORDER BY c), '[]')::text
        FROM pg_db_role_setting s, unnest(s.setconfig) AS c
        WHERE s.setrole = ?::regrole AND s.setdatabase = 0
          AND (c LIKE 'statement_timeout=%' OR c LIKE 'idle_in_transaction_session_timeout=%')
        SQL, [$role]), true, 512, JSON_THROW_ON_ERROR);

    expect($settings('gms_staff'))->toBe(['idle_in_transaction_session_timeout=60s', 'statement_timeout=30s'])
        ->and($settings('gms_citizen'))->toBe(['idle_in_transaction_session_timeout=30s', 'statement_timeout=15s'])
        ->and($settings('gms_worker'))->toBe([])
        ->and($settings('gms_report'))->toBe([]);
});
