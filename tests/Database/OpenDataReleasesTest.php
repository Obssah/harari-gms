<?php

use App\Actions\Analytics\OpenData;
use App\Domain\Analytics\OpenDataReleaseNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Open-data releases (screen A28c; issue #333; Q127): each complete month
| frozen once by the worker, read as the citizen database role. Synthetic
| facts only, written straight into analytics.case_facts.
*/

/**
 * $count facts in $month with the same columns.
 *
 * @param  array<string, mixed>  $columns
 */
function odrFacts(int $count, string $month = '2026-03-01', array $columns = []): void
{
    $columns += ['month' => $month, 'state' => 'registered', 'closed' => false, 'appealed' => false, 'at_l3' => false, 'channel' => 'web'];
    for ($i = 0; $i < $count; $i++) {
        $row = ['case_key' => bin2hex(random_bytes(32))] + $columns;
        DB::insert(
            'INSERT INTO analytics.case_facts ('.implode(', ', array_keys($row)).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).')',
            array_map(fn (mixed $value): mixed => is_bool($value) ? ($value ? 'true' : 'false') : $value, array_values($row)),
        );
    }
}

/** Records the last fact build at $at. */
function odrBuilt(string $at): void
{
    DB::insert(
        'INSERT INTO analytics.facts_built (built_at, facts) VALUES (?, 0) ON CONFLICT (singleton) DO UPDATE SET built_at = EXCLUDED.built_at',
        [$at],
    );
}

/**
 * Releases the due months, as the daily command does; returns the releases
 * made. (Whatever runs as a runtime role is rolled back after the call, so
 * the worker role itself is tried in the last test.)
 */
function odrRelease(): int
{
    return app(OpenData::class)->releaseDue();
}

/** @return list<string> */
function odrMonths(): array
{
    return array_column(test()->asRole('gms_citizen', null, fn (): array => app(OpenData::class)->releases()), 'month');
}

/** @return array<string, mixed> */
function odrRelease1(string $month): array
{
    return test()->asRole('gms_citizen', null, fn (): array => app(OpenData::class)->release($month));
}

function odrGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn (): TestResponse => test()->get($uri));
}

/** The SQLSTATE of the statement, or '' when it runs. */
function odrCode(Closure $callback): string
{
    try {
        DB::transaction(fn () => $callback());
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return '';
}

beforeEach(function () {
    DB::statement('DELETE FROM analytics.case_facts');
    DB::statement('DELETE FROM analytics.facts_built');
    DB::statement('DELETE FROM directory.woredas');
    $this->woredaB = (string) DB::scalar("INSERT INTO directory.woredas (id, code, name, kind) VALUES ('00000000-0000-7000-8000-000000000001', 'W-ODR1', 'Synthetic woreda B', 'urban') RETURNING id");
    $this->woredaA = (string) DB::scalar("INSERT INTO directory.woredas (id, code, name, kind) VALUES ('00000000-0000-7000-8000-000000000002', 'W-ODR2', 'Synthetic woreda A', 'rural') RETURNING id");
    // The facts of March 2026 are complete: built just after it ended, in Addis Ababa.
    odrBuilt('2026-04-01 00:30:00+03');
});

it('reaches the tables only through the functions', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);

    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit'] as $role) {
        expect($can($role, 'analytics.release_open_data()'))->toBe($role === 'gms_worker', $role)
            ->and($can($role, 'citizen.open_data_releases()'))->toBe($role === 'gms_citizen', $role)
            ->and($can($role, 'citizen.open_data_release(date)'))->toBe($role === 'gms_citizen', $role);
        foreach (['open_data_releases', 'open_data_rows'] as $table) {
            expect(DB::scalar("SELECT has_table_privilege(?, 'analytics.{$table}', 'SELECT, INSERT, UPDATE, DELETE')", [$role]))->toBeFalse("{$role} {$table}");
        }
    }
    foreach (['analytics.release_open_data()', 'citizen.open_data_releases()', 'citizen.open_data_release(date)'] as $function) {
        expect($can('public', $function))->toBeFalse($function);
    }
    foreach (['open_data_releases', 'open_data_rows'] as $table) {
        expect(DB::scalar('SELECT relrowsecurity AND relforcerowsecurity FROM pg_class WHERE oid = ?::regclass', ["analytics.{$table}"]))->toBeTrue($table);
    }
});

it('releases nothing before the facts are first built, or before the first case', function () {
    expect(odrRelease())->toBe(0)
        ->and(odrMonths())->toBe([]);

    DB::statement('DELETE FROM analytics.facts_built');
    odrFacts(5);

    expect(odrRelease())->toBe(0)
        ->and(odrMonths())->toBe([]);
});

it('releases each complete month from the first case on, once, and on the audit chain', function () {
    odrFacts(6, '2026-01-01');
    odrFacts(7, '2026-04-01');
    $before = (int) DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'open_data.released'");

    // Built on 1 April in Addis Ababa: January to March are complete, April is not.
    expect(odrRelease())->toBe(3)
        ->and(odrMonths())->toBe(['2026-03', '2026-02', '2026-01'])
        ->and(odrRelease())->toBe(0);

    $events = DB::select("SELECT actor_kind, actor_ref, subject, data FROM audit.events WHERE action = 'open_data.released' ORDER BY id OFFSET ?", [$before]);
    expect(array_column($events, 'subject'))->toBe([
        'analytics.open_data_releases:2026-01', 'analytics.open_data_releases:2026-02', 'analytics.open_data_releases:2026-03',
    ])
        ->and($events[0]->actor_kind)->toBe('system')
        ->and($events[0]->actor_ref)->toBeNull()
        ->and(json_decode($events[0]->data, true)['month'])->toBe('2026-01');

    // Each release holds its own month's rows only.
    expect(odrRelease1('2026-01')['rows'][0])->toMatchArray(['grouping' => 'region', 'filed' => 6])
        ->and(odrRelease1('2026-02')['rows'][0])->toMatchArray(['grouping' => 'region', 'filed' => null])
        ->and(count(odrRelease1('2026-01')['rows']))->toBe(count(odrRelease1('2026-02')['rows']))
        ->and(array_count_values(array_column(odrRelease1('2026-01')['rows'], 'grouping'))['region'])->toBe(1);

    // Built in May: April is complete now and released; the others are kept.
    odrBuilt('2026-05-02 06:00:00+03');
    expect(odrRelease())->toBe(1)
        ->and(odrMonths())->toBe(['2026-04', '2026-03', '2026-02', '2026-01'])
        ->and(odrRelease1('2026-04')['rows'][0])->toMatchArray(['grouping' => 'region', 'filed' => 7]);
});

it('uses the Addis Ababa day of the last build, whatever the session time zone', function () {
    odrFacts(5, '2026-02-01');
    odrFacts(5, '2026-03-01');
    DB::statement("SET TIME ZONE 'UTC'");

    odrBuilt('2026-03-31 20:59:59+00');
    expect(odrRelease())->toBe(1)
        ->and(odrMonths())->toBe(['2026-02']);

    odrBuilt('2026-03-31 21:00:00+00');
    expect(odrRelease())->toBe(1)
        ->and(odrMonths())->toBe(['2026-03', '2026-02']);
});

it('releases at most the last 24 complete months', function () {
    odrFacts(5, '2023-01-01');

    expect(odrRelease())->toBe(24)
        ->and(odrMonths()[0])->toBe('2026-03')
        ->and(odrMonths()[23])->toBe('2024-04');
});

it('freezes a month as the public statistics gave it, for every grouping', function () {
    odrFacts(9, '2026-03-01', ['woreda_id' => '00000000-0000-7000-8000-000000000001', 'closed' => true, 'state' => 'closed', 'days_to_close' => 12]);
    odrFacts(6, '2026-03-01', ['woreda_id' => '00000000-0000-7000-8000-000000000002', 'channel' => 'sms', 'rating' => 4]);
    odrFacts(5, '2026-03-01', ['channel' => 'sms']);
    odrRelease();

    $release = odrRelease1('2026-03');
    $live = test()->asRole('gms_citizen', null, fn (): array => DB::select(
        "SELECT g.by AS breakdown, s.group_key, s.name, s.filed, s.closed_rate, s.median_days, s.mean_rating
           FROM unnest(ARRAY['region', 'woreda', 'category', 'channel']) g(by)
           CROSS JOIN LATERAL citizen.public_statistics('2026-03-01', '2026-03-01', g.by) s",
    ));

    expect($release['month'])->toBe('2026-03')
        ->and(DB::scalar('SELECT ?::timestamptz = ?::timestamptz', [$release['facts_built_at'], '2026-04-01 00:30:00+03']))->toBeTrue()
        ->and(array_map(fn (array $r): array => [$r['grouping'], $r['group'], $r['name'], $r['filed']], $release['rows']))
        ->toBe(array_map(fn (object $r): array => [$r->breakdown, $r->group_key, $r->name, $r->filed], $live))
        ->and(array_slice(array_map(fn (array $r): array => [$r['grouping'], $r['group'], $r['name'], $r['filed']], $release['rows']), 0, 4))->toBe([
            ['region', 'region', null, 20],
            ['woreda', $this->woredaA, 'Synthetic woreda A', 6],
            ['woreda', $this->woredaB, 'Synthetic woreda B', 9],
            ['woreda', 'none', null, 5],
        ])
        ->and($release['rows'][0])->toMatchArray(['closed_rate' => 0.45, 'median_days' => 12.0, 'mean_rating' => 4.0])
        ->and(collect($release['rows'])->firstWhere('group', 'sms'))->toMatchArray(['grouping' => 'channel', 'filed' => 11])
        ->and(collect($release['rows'])->firstWhere('group', 'web'))->toMatchArray(['grouping' => 'channel', 'filed' => 9])
        ->and(array_values(array_unique(array_column($release['rows'], 'grouping'))))->toBe(['region', 'woreda', 'category', 'channel']);

    // Later cases and closures move the live statistics, not the release.
    odrFacts(10, '2026-03-01', ['woreda_id' => '00000000-0000-7000-8000-000000000002']);
    odrBuilt('2026-04-02 03:40:00+03');
    expect(odrRelease())->toBe(0)
        ->and(odrRelease1('2026-03'))->toBe($release);
});

it('keeps the names as they were at release, in English', function () {
    odrFacts(5, '2026-03-01', ['woreda_id' => '00000000-0000-7000-8000-000000000002']);
    $translator = $this->staff('Translator Odr');
    $reviewer = $this->staff('Reviewer Odr');
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.woredas', ?, 'name', 'om', 'Aanaa fakkeenyaa A', 'Synthetic woreda A', 'approved', ?, ?, now())",
        [$this->woredaA, $translator, $reviewer],
    );
    odrRelease();
    DB::update("UPDATE directory.woredas SET name = 'Renamed woreda' WHERE id = ?", [$this->woredaA]);

    expect(collect(odrRelease1('2026-03')['rows'])->firstWhere('group', $this->woredaA)['name'])->toBe('Synthetic woreda A');
});

it('never changes a release, and refuses a small count', function () {
    odrFacts(5, '2026-03-01');
    odrRelease();

    expect(odrCode(fn () => DB::update('UPDATE analytics.open_data_releases SET released_at = now()')))->toBe('42501')
        ->and(odrCode(fn () => DB::delete('DELETE FROM analytics.open_data_releases')))->toBe('42501')
        ->and(odrCode(fn () => DB::statement('TRUNCATE analytics.open_data_releases CASCADE')))->toBe('42501')
        ->and(odrCode(fn () => DB::update('UPDATE analytics.open_data_rows SET filed = 6')))->toBe('42501')
        ->and(odrCode(fn () => DB::delete('DELETE FROM analytics.open_data_rows')))->toBe('42501')
        ->and(odrCode(fn () => DB::statement('TRUNCATE analytics.open_data_rows')))->toBe('42501')
        ->and(odrCode(fn () => DB::insert("INSERT INTO analytics.open_data_releases (month, facts_built_at) VALUES ('2026-03-01', now())")))->toBe('23505')
        ->and(odrCode(fn () => DB::insert("INSERT INTO analytics.open_data_releases (month, facts_built_at) VALUES ('2026-01-02', now())")))->toBe('23514');

    $row = fn (string $key, string $columns, string $values): Closure => fn () => DB::insert(
        "INSERT INTO analytics.open_data_rows (month, breakdown, position, group_key{$columns}) VALUES ('2026-03-01', 'channel', 99, ?{$values})", [$key],
    );
    expect(odrCode($row('x1', ', filed', ', 4')))->toBe('23514')
        ->and(odrCode($row('x2', ', filed', ', 5')))->toBe('')
        ->and(odrCode($row('x3', ', closed_rate', ', 1.001')))->toBe('23514')
        ->and(odrCode($row('x4', ', closed_rate', ', -0.1')))->toBe('23514')
        ->and(odrCode($row('x5', ', on_time_rate', ', -0.1')))->toBe('23514')
        ->and(odrCode($row('x6', ', appeal_rate', ', -0.1')))->toBe('23514')
        ->and(odrCode($row('x7', ', mean_rating', ', 0.5')))->toBe('23514')
        ->and(odrCode($row('x8', ', mean_rating', ', 5.01')))->toBe('23514')
        ->and(odrCode($row('x9', ', median_days', ', -1')))->toBe('23514')
        ->and(odrCode(fn () => DB::insert("INSERT INTO analytics.open_data_rows (month, breakdown, position, group_key) VALUES ('2026-03-01', 'office', 1, 'y')")))->toBe('23514')
        ->and(odrCode(fn () => DB::insert("INSERT INTO analytics.open_data_rows (month, breakdown, position, group_key) VALUES ('2026-03-01', 'channel', 0, 'y')")))->toBe('23514')
        ->and(odrCode(fn () => DB::insert("INSERT INTO analytics.open_data_rows (month, breakdown, position, group_key) VALUES ('2026-03-01', 'channel', 1, 'y')")))->toBe('23505')
        ->and(odrCode(fn () => DB::insert("INSERT INTO analytics.open_data_rows (month, breakdown, position, group_key) VALUES ('2026-02-01', 'channel', 1, 'y')")))->toBe('23503');
});

it('answers an unknown or malformed month as not found', function () {
    odrFacts(5, '2026-03-01');
    odrRelease();

    foreach (['2026-02', '2026-13', '2026-00', '26-03', '2026-03-01'] as $month) {
        expect(fn () => odrRelease1($month))->toThrow(OpenDataReleaseNotFound::class, 'No open-data release covers that month.');
    }
    $code = test()->asRole('gms_citizen', null, function (): string {
        try {
            DB::select("SELECT * FROM citizen.open_data_release('2026-02-01')");
        } catch (QueryException $e) {
            return $e->getCode().' '.$e->getPrevious()?->getMessage();
        }

        return '';
    });
    expect($code)->toStartWith('P0002')->toContain('no open-data release for that month');
});

it('serves the list and a release as JSON, and a release as CSV', function () {
    odrFacts(9, '2026-03-01', ['woreda_id' => '00000000-0000-7000-8000-000000000001', 'closed' => true, 'state' => 'closed', 'days_to_close' => 12]);
    odrFacts(6, '2026-03-01', ['woreda_id' => '00000000-0000-7000-8000-000000000002']);
    odrRelease();

    $list = odrGet('/api/v1/open-data')->assertOk()
        ->assertHeader('Cache-Control', 'max-age=300, public');
    expect($list->json('k'))->toBe(5)
        ->and(array_column($list->json('releases'), 'month'))->toBe(['2026-03']);

    $json = odrGet('/api/v1/open-data/2026-03')->assertOk()
        ->assertHeader('Cache-Control', 'max-age=300, public');
    expect($json->json('k'))->toBe(5)
        ->and($json->json('month'))->toBe('2026-03')
        ->and($json->json('rows.0'))->toBe(['grouping' => 'region', 'group' => 'region', 'name' => null, 'filed' => 15,
            'closed_rate' => 0.6, 'on_time_rate' => null, 'median_days' => 12, 'appeal_rate' => null, 'mean_rating' => null])
        ->and(odrGet('/api/v1/open-data/2026-03?format=json')->json())->toBe($json->json());

    $csv = odrGet('/api/v1/open-data/2026-03?format=csv')->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertHeader('Content-Disposition', 'attachment; filename="grievance-statistics-2026-03.csv"')
        ->assertHeader('Cache-Control', 'max-age=300, public');
    $lines = explode("\r\n", $csv->getContent() ?: '');
    expect($lines[0])->toBe('grouping,group,name,filed,closed_rate,on_time_rate,median_days,appeal_rate,mean_rating')
        ->and($lines[1])->toBe('region,region,,15,0.6,,12,,')
        // Woreda A's 6 is hidden with the 0 of "none", since one hidden count alone could be worked out.
        ->and($lines[2])->toBe("woreda,{$this->woredaA},Synthetic woreda A,,,,,,")
        ->and($lines[3])->toBe("woreda,{$this->woredaB},Synthetic woreda B,9,,,12,,")
        ->and(end($lines))->toBe('')
        ->and(count($lines))->toBe(count($json->json('rows')) + 2);
});

it('answers 404 for a month with no release and 422 for an unknown format', function () {
    odrFacts(5, '2026-03-01');
    odrRelease();

    foreach (['/api/v1/open-data/2026-02', '/api/v1/open-data/2026-13', '/api/v1/open-data/2026-02?format=csv'] as $uri) {
        odrGet($uri)->assertNotFound()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJson(['message' => 'No open-data release covers this month. Choose a month from the list.']);
    }
    odrGet('/api/v1/open-data/2026-3')->assertNotFound();
    test()->asRole('gms_citizen', null, fn () => test()->getJson('/api/v1/open-data/2026-03?format=xlsx'))->assertStatus(422);
});

it('writes CSV cells that a spreadsheet reads as text', function () {
    $rows = [
        ['grouping' => 'woreda', 'group' => 'a', 'name' => '=SUM(A1)', 'filed' => 5, 'closed_rate' => 0.125, 'on_time_rate' => 1.0,
            'median_days' => 0.0, 'appeal_rate' => null, 'mean_rating' => 3.5],
        ['grouping' => 'woreda', 'group' => 'b', 'name' => 'Woreda "B", north', 'filed' => null, 'closed_rate' => null, 'on_time_rate' => null,
            'median_days' => null, 'appeal_rate' => null, 'mean_rating' => null],
        ['grouping' => 'woreda', 'group' => 'c', 'name' => "+1\nline", 'filed' => null],
        ['grouping' => 'woreda', 'group' => 'd', 'name' => '-x'],
        ['grouping' => 'woreda', 'group' => 'e', 'name' => '@x'],
        ['grouping' => 'woreda', 'group' => 'f', 'name' => "\tx"],
        ['grouping' => 'woreda', 'group' => 'g', 'name' => "\rx"],
        ['grouping' => 'woreda', 'group' => 'h', 'name' => 'x=1'],
    ];

    expect(explode("\r\n", OpenData::csv($rows)))->toBe([
        'grouping,group,name,filed,closed_rate,on_time_rate,median_days,appeal_rate,mean_rating',
        "woreda,a,'=SUM(A1),5,0.125,1,0,,3.5",
        'woreda,b,"Woreda ""B"", north",,,,,,',
        "woreda,c,\"'+1\nline\",,,,,,",
        "woreda,d,'-x,,,,,,",
        "woreda,e,'@x,,,,,,",
        "woreda,f,'\tx,,,,,,",
        "woreda,g,\"'\rx\",,,,,,",
        'woreda,h,x=1,,,,,,',
        '',
    ]);
});

it('releases from the daily command and as the worker', function () {
    odrFacts(5, '2026-02-01');

    expect($this->asRole('gms_worker', null, fn (): int => app(OpenData::class)->releaseDue()))->toBe(2)
        ->and(odrMonths())->toBe([])
        ->and(Artisan::call('gms:open-data-release'))->toBe(0)
        ->and(Artisan::output())->toContain('Made 2 open-data releases.')
        ->and(odrRelease())->toBe(0);
});
