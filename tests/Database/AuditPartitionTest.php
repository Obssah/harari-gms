<?php

use App\Actions\Audit\EnsureAuditPartitions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| Yearly audit partitions made ahead of time (issue #80; data-model.md §8).
| The audit chain migration made 2026 to 2036; these tests drop an empty
| later year, inside the test's transaction, and let the job make it again.
*/

function apYear(): int
{
    return (int) DB::scalar("SELECT extract(year FROM now() AT TIME ZONE 'UTC')::int");
}

function apLast(): int
{
    return (int) DB::scalar("SELECT max(substring(c.relname FROM 9)::int) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'audit' AND c.relname ~ '^events_y[0-9]{4}$'");
}

/** @return list<string> */
function apTriggers(string $partition): array
{
    return array_map(fn (object $t): string => $t->tgname, DB::select(
        'SELECT tgname FROM pg_trigger WHERE tgrelid = ?::regclass ORDER BY tgname', ["audit.{$partition}"],
    ));
}

it('makes a missing year again, like the others, and audits it', function () {
    $last = apLast();
    $years = $last - apYear();
    DB::statement("DROP TABLE audit.events_y{$last}");

    expect(DB::scalar('SELECT audit.partitioned_through()'))->toBe($last - 1);

    $result = app(EnsureAuditPartitions::class)->handle($years);
    $flags = DB::selectOne("SELECT relrowsecurity, relforcerowsecurity, relispartition FROM pg_class WHERE oid = 'audit.events_y{$last}'::regclass");

    expect($result)->toBe(['created' => ["events_y{$last}"], 'through' => $last])
        ->and($flags)->relrowsecurity->toBeTrue()->relforcerowsecurity->toBeTrue()->relispartition->toBeTrue()
        ->and(apTriggers("events_y{$last}"))->toBe(apTriggers('events_y'.($last - 1)))->toContain('events_no_truncate')
        ->and(DB::scalar('SELECT count(*) FROM pg_policy WHERE polrelid = ?::regclass', ["audit.events_y{$last}"]))->toBe(0)
        ->and(DB::scalar("SELECT pg_get_expr(relpartbound, oid) FROM pg_class WHERE oid = 'audit.events_y{$last}'::regclass"))
        ->toContain("'{$last}-01-01")->toContain("'".($last + 1).'-01-01')
        ->and(DB::selectOne("SELECT actor_kind, subject, data->>'year' AS year FROM audit.events WHERE action = 'audit.partition_created'"))
        ->actor_kind->toBe('system')->subject->toBe("audit.events:events_y{$last}")->year->toBe((string) $last);

    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_audit', 'gms_report'] as $role) {
        expect(DB::scalar("SELECT has_table_privilege(?, 'audit.events_y{$last}', 'SELECT, INSERT, UPDATE, DELETE')", [$role]))->toBeFalse();
    }
});

it('creates nothing when every year is there', function () {
    $years = apLast() - apYear();

    expect(app(EnsureAuditPartitions::class)->handle($years))->toBe(['created' => [], 'through' => apLast()])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'audit.partition_created'"))->toBe(0);
});

it('reports a gap as the end of the cover', function () {
    $gap = apYear() + 2;
    DB::statement("DROP TABLE audit.events_y{$gap}");

    expect(DB::scalar('SELECT audit.partitioned_through()'))->toBe($gap - 1);
});

it('refuses less than one or more than ten years ahead', function (int $years) {
    expect(fn () => DB::transaction(fn () => DB::select('SELECT * FROM audit.ensure_partitions(?)', [$years])))
        ->toThrow(QueryException::class, 'make partitions 1 to 10 years ahead');
})->with([0, -1, 11]);

it('refuses to truncate a partition it made', function () {
    $last = apLast();
    DB::statement("DROP TABLE audit.events_y{$last}");
    app(EnsureAuditPartitions::class)->handle($last - apYear());

    expect(fn () => DB::transaction(fn () => DB::statement("TRUNCATE audit.events_y{$last}")))->toThrow(QueryException::class);
});

it('lets the worker make partitions, and staff only read the cover', function () {
    $last = apLast();
    DB::statement("DROP TABLE audit.events_y{$last}");
    $years = $last - apYear();

    // asRole rolls back, so the worker's partition is gone again after it.
    expect($this->asRole('gms_worker', null, fn () => DB::select('SELECT * FROM audit.ensure_partitions(?) WHERE created', [$years])))->toHaveCount(1)
        ->and($this->asRole('gms_staff', $this->staff('Officer Ap'), fn () => DB::scalar('SELECT audit.partitioned_through()')))->toBe($last - 1)
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->staff('Officer Ap2'), fn () => DB::select('SELECT * FROM audit.ensure_partitions(1)'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM audit.ensure_partitions(1)'))))->toBeTrue();
});

it('runs as a command that fails when next year is not covered', function () {
    $next = apYear() + 1;

    expect(Artisan::call('gms:audit-partitions'))->toBe(0)
        ->and(Artisan::output())->toContain('Audit partitions reach '.apLast());

    DB::statement("DROP TABLE audit.events_y{$next}");
    DB::statement('DROP TABLE audit.events_y'.($next + 1));

    expect(Artisan::call('gms:audit-partitions', ['--years-ahead' => 2]))->toBe(0)
        ->and(Artisan::output())->toContain("Created audit.events_y{$next}.");

    // A stray table where next year's partition should be: not cover.
    DB::statement("DROP TABLE audit.events_y{$next}");
    DB::statement("CREATE TABLE audit.events_y{$next} (id bigint)");

    expect(DB::scalar('SELECT audit.partitioned_through()'))->toBe($next - 1)
        ->and(Artisan::call('gms:audit-partitions'))->toBe(1)
        ->and(Artisan::output())->toContain("audit.events_y{$next} exists but is not a partition");
});
