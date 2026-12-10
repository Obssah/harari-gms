<?php

use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

/*
| The no-IP rule, made checkable (data-model.md §10 rule 4; ADR-0014).
| No column anywhere may hold an IP address or a user agent, except the
| staff-only audit.events.source_ip (and its yearly partitions).
*/

it('has no column for an IP address or a user agent, except the staff audit IP', function () {
    $columns = DB::select(<<<'SQL'
        SELECT table_schema || '.' || table_name || '.' || column_name AS name
        FROM information_schema.columns
        WHERE table_schema = ANY (?::text[])
          AND column_name ~* '(^|_)(ip|ips|ip_address|ipaddr|inet|remote_addr|user_agent|useragent|x_forwarded_for|forwarded_for)($|_)'
          AND NOT (table_schema = 'audit' AND table_name ~ '^events(_y[0-9]{4})?$' AND column_name = 'source_ip')
        SQL, ['{'.implode(',', DatabaseTestCase::GMS_SCHEMAS).',public}']);

    expect(array_column($columns, 'name'))->toBe([]);
});

it('keeps the staff audit IP behind its staff-only check', function () {
    $check = DB::scalar(<<<'SQL'
        SELECT pg_get_constraintdef(oid) FROM pg_constraint
        WHERE conrelid = 'audit.events'::regclass AND conname = 'events_source_ip_staff_only'
        SQL);

    expect($check)->toContain("actor_kind = 'staff'::text")
        ->toContain('source_ip IS NULL');
});

it('has no column typed inet outside the staff audit IP', function () {
    $columns = DB::select(<<<'SQL'
        SELECT table_schema || '.' || table_name || '.' || column_name AS name
        FROM information_schema.columns
        WHERE table_schema = ANY (?::text[])
          AND data_type IN ('inet', 'cidr', 'macaddr', 'macaddr8')
          AND NOT (table_schema = 'audit' AND table_name ~ '^events(_y[0-9]{4})?$' AND column_name = 'source_ip')
        SQL, ['{'.implode(',', DatabaseTestCase::GMS_SCHEMAS).',public}']);

    expect(array_column($columns, 'name'))->toBe([]);
});
