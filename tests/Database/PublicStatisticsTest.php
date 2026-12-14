<?php

use App\Actions\Analytics\PublicStatistics;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The public statistics (screen A28; issue #329; Q125), read as the
| citizen database role. Synthetic facts only, written straight into
| analytics.case_facts, so each test sets exactly what it counts.
*/

/**
 * $count facts in $month with the same columns.
 *
 * @param  array<string, mixed>  $columns
 */
function pstFacts(int $count, array $columns = []): void
{
    $columns += ['month' => '2026-03-01', 'state' => 'registered', 'closed' => false, 'appealed' => false, 'at_l3' => false];
    if ($columns['closed'] === true) {
        $columns += ['days_to_close' => 10];
        $columns['state'] = 'closed';
    }
    for ($i = 0; $i < $count; $i++) {
        $row = ['case_key' => bin2hex(random_bytes(32))] + $columns;
        DB::insert(
            'INSERT INTO analytics.case_facts ('.implode(', ', array_keys($row)).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).')',
            array_map(fn (mixed $value): mixed => is_bool($value) ? ($value ? 'true' : 'false') : $value, array_values($row)),
        );
    }
}

/** Records the last fact build at $at. */
function pstBuilt(string $at): void
{
    DB::insert(
        'INSERT INTO analytics.facts_built (built_at, facts) VALUES (?, 0) ON CONFLICT (singleton) DO UPDATE SET built_at = EXCLUDED.built_at',
        [$at],
    );
}

/** @return array{built_at: ?string, rows: list<array<string, mixed>>} */
function pstStats(?string $from = '2026-03', ?string $to = '2026-03', string $by = 'region', string $locale = 'en'): array
{
    return test()->asRole('gms_citizen', null, fn (): array => app(PublicStatistics::class)->handle($from, $to, $by, $locale));
}

/** @return array<string, mixed> */
function pstRow(array $rows, string $group, string $month = '2026-03'): array
{
    foreach ($rows as $row) {
        if ($row['group'] === $group && $row['month'] === $month) {
            return $row;
        }
    }
    throw new RuntimeException("No row {$group} {$month}");
}

/** The SQLSTATE of the function called as gms_citizen, or '' when it answers. */
function pstCode(?string $from, ?string $to, ?string $by): string
{
    return test()->asRole('gms_citizen', null, function () use ($from, $to, $by): string {
        DB::statement('SAVEPOINT pst');
        try {
            DB::select('SELECT * FROM citizen.public_statistics(?::date, ?::date, ?)', [$from, $to, $by]);

            return '';
        } catch (QueryException $e) {
            DB::statement('ROLLBACK TO SAVEPOINT pst');

            return (string) $e->getCode();
        }
    });
}

function pstGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn (): TestResponse => test()->getJson($uri));
}

/** Turns public.statistics on, as an administrator does in D13: the flag is off at launch (Q93). */
function pstFlagOn(): void
{
    DB::update(
        "UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'public.statistics'",
        [test()->staff('Administrator Pst')],
    );
}

beforeEach(function () {
    pstFlagOn();
    DB::statement('DELETE FROM analytics.case_facts');
    DB::statement('DELETE FROM analytics.facts_built');
    // The facts of March 2026 are complete: built just after it ended, in Addis Ababa.
    pstBuilt('2026-04-01 00:30:00+03');
});

it('lets only the citizen role call it, and gives it nothing else in analytics', function () {
    $can = fn (string $role): bool => (bool) DB::scalar(
        "SELECT has_function_privilege(?, 'citizen.public_statistics(date, date, text, text[])', 'EXECUTE')", [$role],
    );

    foreach (['gms_citizen', 'gms_staff', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
        expect($can($role))->toBe($role === 'gms_citizen', $role);
    }
    expect(DB::scalar("SELECT has_schema_privilege('gms_citizen', 'analytics', 'USAGE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'citizen.public_statistics(date, date, text, text[])', 'EXECUTE')"))->toBeFalse();
});

it('shows nothing before the facts are first built', function () {
    DB::statement('DELETE FROM analytics.facts_built');
    pstFacts(9);

    expect(pstStats())->toBe(['built_at' => null, 'rows' => []])
        ->and(pstStats(null, null))->toBe(['built_at' => null, 'rows' => []])
        ->and(pstGet('/api/v1/statistics')->assertOk()->json())->toBe(['by' => 'region', 'k' => 5, 'built_at' => null, 'rows' => []]);
});

it('hides a count under 5, zero included, and shows the build time', function () {
    pstFacts(4);
    pstFacts(5, ['month' => '2026-02-01']);

    $stats = pstStats('2026-01', '2026-03');

    expect(array_column($stats['rows'], 'month'))->toBe(['2026-01', '2026-02', '2026-03'])
        ->and(array_column($stats['rows'], 'filed'))->toBe([null, 5, null])
        ->and(pstRow($stats['rows'], 'region'))->toBe(['month' => '2026-03', 'group' => 'region', 'name' => null, 'name_lang' => null,
            'filed' => null, 'closed_rate' => null, 'on_time_rate' => null, 'median_days' => null, 'appeal_rate' => null, 'mean_rating' => null])
        ->and(DB::scalar('SELECT ?::timestamptz = ?::timestamptz', [$stats['built_at'], '2026-04-01 00:30:00+03']))->toBeTrue();
});

it('covers only complete months, as of the last build in Addis Ababa', function () {
    pstFacts(5, ['month' => '2026-04-01']);

    // Built on 1 April in Addis Ababa: March is complete, April is not.
    expect(pstCode('2026-03-01', '2026-03-01', 'region'))->toBe('')
        ->and(pstCode('2026-04-01', '2026-04-01', 'region'))->toBe('22023')
        ->and(pstCode('2026-03-15', '2026-03-31', 'region'))->toBe('');

    // 31 March 21:30 UTC is already 1 April in Addis Ababa, whatever the session's time zone.
    DB::statement("SET TIME ZONE 'UTC'");
    pstBuilt('2026-03-31 21:30:00+00');
    expect(pstCode('2026-03-01', '2026-03-01', 'region'))->toBe('');
    pstBuilt('2026-03-31 20:59:59+00');
    expect(pstCode('2026-03-01', '2026-03-01', 'region'))->toBe('22023')
        ->and(pstCode('2026-02-01', '2026-02-01', 'region'))->toBe('');

    // Built later in May: April is complete now.
    pstBuilt('2026-05-20 12:00:00+03');
    expect(pstRow(pstStats('2026-04', '2026-04')['rows'], 'region', '2026-04')['filed'])->toBe(5);
});

it('defaults to the last 12 complete months, and covers 1 to 24', function () {
    $months = fn (array $stats): array => array_column($stats['rows'], 'month');

    expect($months(pstStats(null, null)))->toBe(['2025-04', '2025-05', '2025-06', '2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03'])
        ->and($months(pstStats(null, '2025-12')))->toHaveCount(12)->and($months(pstStats(null, '2025-12'))[0])->toBe('2025-01')
        ->and($months(pstStats('2026-02', null)))->toBe(['2026-02', '2026-03'])
        ->and($months(pstStats('2024-04', '2026-03')))->toHaveCount(24)
        ->and(pstCode('2024-03-01', '2026-03-01', 'region'))->toBe('22023')
        ->and(pstCode('2026-03-01', '2026-02-01', 'region'))->toBe('22023')
        ->and(pstCode('2026-04-01', null, 'region'))->toBe('22023')
        ->and(pstCode(null, null, 'office'))->toBe('22023')
        ->and(pstCode(null, null, null))->toBe('22023');

    expect(fn () => pstStats('2024-03', '2026-03'))->toThrow(InvalidArgumentException::class, 'The statistics cover 1 to 24 complete months, by one of: region, woreda, category, channel.')
        ->and(fn () => pstStats(null, null, 'office'))->toThrow(InvalidArgumentException::class);
});

it('hides the smallest shown count when only one in a month is hidden', function () {
    DB::statement('DELETE FROM directory.woredas');
    // Named so that name order and id order differ: rows come in name order, "none" last.
    $big = (string) DB::scalar("INSERT INTO directory.woredas (id, code, name, kind) VALUES ('00000000-0000-7000-8000-000000000001', 'W-PST1', 'Synthetic woreda B', 'urban') RETURNING id");
    $small = (string) DB::scalar("INSERT INTO directory.woredas (id, code, name, kind) VALUES ('00000000-0000-7000-8000-000000000002', 'W-PST2', 'Synthetic woreda A', 'rural') RETURNING id");
    pstFacts(9, ['woreda_id' => $big]);
    pstFacts(6, ['woreda_id' => $small]);
    pstFacts(3);
    // In February nothing is hidden, so everything shows.
    pstFacts(9, ['woreda_id' => $big, 'month' => '2026-02-01']);
    pstFacts(6, ['woreda_id' => $small, 'month' => '2026-02-01']);
    pstFacts(5, ['month' => '2026-02-01']);

    $rows = pstStats('2026-02', '2026-03', 'woreda')['rows'];

    expect(array_map(fn (array $row): array => [$row['month'], $row['group'], $row['name'], $row['filed']], $rows))->toBe([
        ['2026-02', $small, 'Synthetic woreda A', 6],
        ['2026-02', $big, 'Synthetic woreda B', 9],
        ['2026-02', 'none', null, 5],
        ['2026-03', $small, 'Synthetic woreda A', null],
        ['2026-03', $big, 'Synthetic woreda B', 9],
        ['2026-03', 'none', null, null],
    ]);
});

it('shows a share only when 5 cases have it and 5 do not', function (int $with, int $without, ?float $rate) {
    pstFacts($with, ['closed' => true, 'on_time' => true, 'appealed' => true]);
    pstFacts($without, ['closed' => true, 'on_time' => false]);

    $closed = pstRow(pstStats('2026-03', '2026-03')['rows'], 'region');
    expect($closed['on_time_rate'])->toBe($rate)
        ->and($closed['appeal_rate'])->toBe($rate)
        ->and($closed['closed_rate'])->toBeNull();

    // The same numbers closed and still open.
    DB::statement('DELETE FROM analytics.case_facts');
    pstFacts($with, ['closed' => true]);
    pstFacts($without);
    expect(pstRow(pstStats()['rows'], 'region')['closed_rate'])->toBe($rate);
})->with([
    'five and five' => [5, 5, 0.5],
    'six and seven' => [6, 7, 0.462],
    'four with' => [4, 9, null],
    'four without' => [9, 4, null],
]);

it('shares on-time over the cases with a clock only', function () {
    pstFacts(5, ['closed' => true, 'on_time' => true]);
    pstFacts(5, ['closed' => true, 'on_time' => false]);
    pstFacts(20, ['closed' => true]);

    expect(pstRow(pstStats()['rows'], 'region')['on_time_rate'])->toBe(0.5);
});

it('shows the median days over 5 closed cases and the mean rating over 5 ratings', function () {
    foreach ([2, 4, 6, 8] as $days) {
        pstFacts(1, ['closed' => true, 'days_to_close' => $days, 'rating' => 5]);
    }
    pstFacts(1, ['closed' => true, 'days_to_close' => 31]);
    pstFacts(1, ['month' => '2026-02-01', 'closed' => true, 'rating' => 2]);
    foreach ([1, 2, 2, 4, 5, 5] as $score) {
        pstFacts(1, ['month' => '2026-02-01', 'rating' => $score]);
    }

    $rows = pstStats('2026-02', '2026-03')['rows'];

    expect(pstRow($rows, 'region')['median_days'])->toBe(6.0)
        ->and(pstRow($rows, 'region')['mean_rating'])->toBeNull()
        ->and(pstRow($rows, 'region', '2026-02')['median_days'])->toBeNull()
        ->and(pstRow($rows, 'region', '2026-02')['mean_rating'])->toBe(3.0);
});

it('counts a case under the top of its category tree, and names it in the reader\'s language', function () {
    $translator = $this->staff('Translator Pst');
    $reviewer = $this->staff('Reviewer Pst');
    $top = (string) DB::scalar("INSERT INTO config.categories (key, name, sort_order) VALUES ('pst_land', 'Synthetic land', 1) RETURNING id");
    $child = (string) DB::scalar("INSERT INTO config.categories (key, name, parent_id) VALUES ('pst_land_permit', 'Synthetic permit', ?) RETURNING id", [$top]);
    $leaf = (string) DB::scalar("INSERT INTO config.categories (key, name, parent_id) VALUES ('pst_land_permit_late', 'Synthetic late permit', ?) RETURNING id", [$child]);
    $other = (string) DB::scalar("INSERT INTO config.categories (key, name, active) VALUES ('pst_water', 'Synthetic water', false) RETURNING id");
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('config.categories', ?, 'name', 'om', 'Lafa fakkeenyaa', 'Synthetic land', 'approved', ?, ?, now())",
        [$top, $translator, $reviewer],
    );
    pstFacts(2, ['category_id' => $top]);
    pstFacts(2, ['category_id' => $child]);
    pstFacts(2, ['category_id' => $leaf]);
    pstFacts(5, ['category_id' => $other]);
    pstFacts(5);

    $rows = pstStats(by: 'category', locale: 'om')['rows'];
    $groups = array_column($rows, 'group');

    expect(pstRow($rows, $top))->toMatchArray(['name' => 'Lafa fakkeenyaa', 'name_lang' => 'om', 'filed' => 6])
        ->and(pstRow($rows, $other))->toMatchArray(['name' => 'Synthetic water', 'name_lang' => 'en', 'filed' => 5])
        ->and(pstRow($rows, 'none')['filed'])->toBe(5)
        ->and($groups)->not->toContain($child)->not->toContain($leaf)
        ->and(end($groups))->toBe('none');
});

it('groups by channel, with every channel listed', function () {
    pstFacts(7, ['channel' => 'web']);
    pstFacts(6, ['channel' => 'sms']);
    pstFacts(5, ['channel' => 'paper']);

    $filed = array_column(pstStats(by: 'channel')['rows'], 'filed', 'group');

    expect($filed)->toBe(['app' => null, 'assisted' => null, 'paper' => 5, 'sms' => 6, 'telegram' => null, 'web' => 7]);
});

it('answers GET /api/v1/statistics for anyone, and lets caches keep it', function () {
    pstFacts(7);

    $response = pstGet('/api/v1/statistics?from=2026-03&to=2026-03&lang=am')->assertOk()->assertHeader('Content-Language', 'am');

    expect($response->json('by'))->toBe('region')
        ->and($response->json('k'))->toBe(5)
        ->and($response->json('rows'))->toBe([['month' => '2026-03', 'group' => 'region', 'name' => null, 'name_lang' => null, 'filed' => 7,
            'closed_rate' => null, 'on_time_rate' => null, 'median_days' => null, 'appeal_rate' => null, 'mean_rating' => null]])
        ->and($response->json('built_at'))->not->toBeNull()
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')
        ->and($response->headers->get('Vary'))->toContain('Accept-Language')
        ->and($response->headers->getCookies())->toBe([])
        ->and(pstGet('/api/v1/statistics?by=channel')->assertOk()->json('rows'))->toHaveCount(72);
});

it('names woredas in the language of the answer', function () {
    $woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-PST3', 'Synthetic woreda C', 'urban') RETURNING id");
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.woredas', ?, 'name', 'om', 'Aanaa fakkeenyaa C', 'Synthetic woreda C', 'approved', ?, ?, now())",
        [$woreda, $this->staff('Translator Pst'), $this->staff('Reviewer Pst')],
    );
    pstFacts(6, ['woreda_id' => $woreda]);
    pstFacts(5);

    $name = fn (string $lang): array => collect(pstGet("/api/v1/statistics?by=woreda&from=2026-03&to=2026-03&lang={$lang}")->assertOk()->json('rows'))
        ->firstWhere('group', $woreda);

    expect($name('om'))->toMatchArray(['name' => 'Aanaa fakkeenyaa C', 'name_lang' => 'om', 'filed' => 6])
        ->and($name('en'))->toMatchArray(['name' => 'Synthetic woreda C', 'name_lang' => 'en']);
});

it('refuses a bad month or grouping with 422', function (string $query, ?string $field) {
    $response = pstGet("/api/v1/statistics?{$query}")->assertStatus(422);

    if ($field === null) {
        expect($response->json())->toBe(['message' => __('api.statistics.invalid')])
            ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    } else {
        $response->assertJsonValidationErrors([$field]);
    }
})->with([
    'from not a month' => ['from=2026-3', 'from'],
    'to a day' => ['to=2026-03-01', 'to'],
    'unknown grouping' => ['by=office', 'by'],
    'an incomplete month' => ['to=2026-04', null],
    'over 24 months' => ['from=2024-03&to=2026-03', null],
    'from after to' => ['from=2026-03&to=2026-02', null],
]);
