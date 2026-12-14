<?php

use App\Http\Controllers\Citizen\StatisticsPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Screen A28 on the citizen site: the public statistics as a table (issue
| #858; Q125, Q244). Synthetic facts written straight into
| analytics.case_facts, so each test sets exactly what it counts.
*/

/** $count facts in the month (Y-m) with the same columns. */
function stpFacts(int $count, string $month, array $columns = []): void
{
    $columns += ['state' => 'registered', 'closed' => false, 'appealed' => false, 'at_l3' => false];
    if ($columns['closed'] === true) {
        $columns += ['days_to_close' => 10];
        $columns['state'] = 'closed';
    }
    for ($i = 0; $i < $count; $i++) {
        $row = ['case_key' => bin2hex(random_bytes(32)), 'month' => $month.'-01'] + $columns;
        DB::insert(
            'INSERT INTO analytics.case_facts ('.implode(', ', array_keys($row)).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).')',
            array_map(fn (mixed $value): mixed => is_bool($value) ? ($value ? 'true' : 'false') : $value, array_values($row)),
        );
    }
}

/** Records the last fact build: the statistics show nothing before the first. */
function stpBuilt(): void
{
    DB::insert('INSERT INTO analytics.facts_built (built_at, facts) VALUES (now(), 0) ON CONFLICT (singleton) DO UPDATE SET built_at = EXCLUDED.built_at');
}

function stpGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn () => test()->get($uri));
}

/** Turns public.statistics on, as an administrator does in D13: the flag is off at launch (Q93). */
function stpFlagOn(): void
{
    DB::update(
        "UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'public.statistics'",
        [test()->staff('Administrator Stp')],
    );
}

beforeEach(function () {
    stpFlagOn();
});

it('gives the last 12 complete months, newest first, as Gregorian month names', function () {
    $months = StatisticsPage::months();
    [$year, $number] = array_map(intval(...), explode('-', $months[0]));

    expect($months)->toHaveCount(12)
        ->and($months[0] > $months[11])->toBeTrue()
        ->and(StatisticsPage::label($months[0]))->toBe(__('common.month.gc.'.$number).' '.$year);
});

it('shows the region by month, newest first, with a dash for every hidden number', function () {
    stpBuilt();
    [$last, $before] = StatisticsPage::months();
    stpFacts(4, $last, ['closed' => true, 'days_to_close' => 3]);
    stpFacts(8, $last);
    stpFacts(3, $before);

    $html = (string) stpGet('/en/statistics')->assertOk()->getContent();

    $newest = strpos($html, '<th scope="row" lang="en">'.e(StatisticsPage::label($last)).'</th>');
    $older = strpos($html, '<th scope="row" lang="en">'.e(StatisticsPage::label($before)).'</th>');
    expect($newest)->toBeInt()
        ->and($older)->toBeGreaterThan($newest)
        ->and($html)->toContain('<td data-col="filed">12</td>')
        ->and($html)->toContain('<td data-col="closed" class="stats-hidden"><span aria-hidden="true">–</span><span class="visually-hidden">'.e(__('stats.hidden_cell', [], 'en')).'</span></td>')
        ->and($html)->toContain('<caption id="stats-caption">'.e(__('stats.caption.region', [], 'en')).'</caption>')
        ->and($html)->toContain(e(__('stats.hidden', ['k' => 5], 'en')))
        ->and($html)->toContain('aria-current="true">'.e(__('stats.by.region', [], 'en')).'</a>')
        ->and($html)->not->toContain('data-stats="month"');
});

it('shows shares, typical days and ratings once enough cases have them', function () {
    stpBuilt();
    [$last] = StatisticsPage::months();
    stpFacts(6, $last, ['closed' => true, 'days_to_close' => 4, 'on_time' => true, 'rating' => 4]);
    stpFacts(6, $last);

    $html = (string) stpGet('/en/statistics')->assertOk()->getContent();

    expect($html)->toContain('<td data-col="filed">12</td>')
        ->and($html)->toContain('<td data-col="closed">50%</td>')
        ->and($html)->toContain('<td data-col="median_days">4 days</td>')
        ->and($html)->toContain('<td data-col="rating">4.0 out of 5</td>');
});

it('shows one month by channel, every channel named, the last complete month by default', function () {
    stpBuilt();
    [$last, $before] = StatisticsPage::months();
    stpFacts(7, $last, ['channel' => 'web']);
    stpFacts(6, $before, ['channel' => 'sms']);

    $html = (string) stpGet('/am/statistics?by=channel')->assertOk()->getContent();

    expect($html)->toContain('<input type="hidden" name="by" value="channel">')
        ->and($html)->toContain('<option value="'.$last.'" selected>')
        ->and($html)->toContain('<th scope="row" lang="am">'.e(__('stats.channel.web', [], 'am')).'</th>')
        ->and($html)->toContain('<th scope="row" lang="am">'.e(__('stats.channel.paper', [], 'am')).'</th>')
        ->and(substr_count($html, '<th scope="row"'))->toBe(6)
        ->and($html)->toContain('<td data-col="filed">7</td>');

    $html = (string) stpGet('/am/statistics?by=channel&month='.$before)->assertOk()->getContent();
    expect($html)->toContain('<option value="'.$before.'" selected>')
        ->and($html)->toContain('<td data-col="filed">6</td>')
        ->and($html)->not->toContain('<td data-col="filed">7</td>');
});

it('names a woreda in its own language and ignores a month or grouping it does not offer', function () {
    stpBuilt();
    [$last] = StatisticsPage::months();
    $woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-STP1', 'Synthetic woreda stp', 'urban') RETURNING id");
    stpFacts(9, $last, ['woreda_id' => $woreda]);

    $html = (string) stpGet('/am/statistics?by=woreda&month=1999-01')->assertOk()->getContent();
    expect($html)->toContain('<th scope="row" lang="en">Synthetic woreda stp</th>')
        ->and($html)->toContain('<option value="'.$last.'" selected>');

    $html = (string) stpGet('/en/statistics?by=nonsense')->assertOk()->getContent();
    expect($html)->toContain('aria-current="true">'.e(__('stats.by.region', [], 'en')).'</a>');
});

it('says so before the first build, then shows every month with dashes, and is linked from every footer', function () {
    $html = (string) stpGet('/en/statistics')->assertOk()->getContent();
    expect($html)->toContain('data-stats="none"')
        ->and($html)->not->toContain('data-stats="built"');

    stpBuilt();
    $html = (string) stpGet('/en/statistics')->assertOk()->getContent();
    expect($html)->toContain('data-stats="table"')
        ->and(substr_count($html, '<th scope="row"'))->toBe(12)
        ->and(substr_count($html, '<span aria-hidden="true">–</span>'))->toBe(72)
        ->and($html)->toContain('data-stats="built"');

    expect((string) stpGet('/en/emergency')->getContent())->toContain('<a href="'.url('/en/statistics').'">'.e(__('site.statistics_link', [], 'en')).'</a>');
});
