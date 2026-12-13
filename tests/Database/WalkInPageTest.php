<?php

use App\Http\Controllers\Citizen\WalkInPage;
use App\Support\Letters\LetterComposer;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Screen A29 on the citizen site: where to file in person (issue #856;
| Q135, Q137, Q243). Synthetic offices, places and holidays, added as the
| test's own role and rolled back.
*/

function wkpGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn () => test()->get($uri));
}

function wkpDay(int $days): string
{
    return (string) DB::scalar("SELECT ((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::integer)::text", [$days]);
}

beforeEach(function () {
    $this->staffer = $this->staff('Entered Wkp');
    $woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-WKP1', 'Synthetic woreda', 'urban') RETURNING id");
    $this->kebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-WKP1', 'Synthetic kebele') RETURNING id", [$woreda]);
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name, woreda_id) VALUES ('OFF-WKP-A', 'Synthetic woreda office', ?) RETURNING id", [$woreda]);
    $this->region = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-WKP-R', 'Synthetic regional office') RETURNING id");
});

it('says so when no desk can be shown', function () {
    $html = (string) wkpGet('/en/walk-in')->assertOk()->getContent();

    expect($html)->toContain('data-walk-in="none"')
        ->and($html)->not->toContain('data-walk-in="point"')
        ->and($html)->not->toContain('data-walk-in="closed"')
        ->and($html)->toContain('<a href="'.url('/api/v1/paper-form?lang=en').'">');
});

it('lists the active desks by woreda, regional offices first, with kebele, days and hours', function () {
    DB::insert("INSERT INTO directory.walk_in_points (office_id, kebele_id, days, opens, closes) VALUES (?, ?, '{1,2,3,4,5}', '08:30', '17:00')", [$this->office, $this->kebele]);
    DB::insert("INSERT INTO directory.walk_in_points (office_id, days, opens, closes) VALUES (?, '{6,1,3}', '09:00', '12:30')", [$this->region]);
    DB::insert("INSERT INTO directory.walk_in_points (office_id, days, opens, closes, active) VALUES (?, '{1}', '09:00', '10:00', false)", [$this->office]);

    $html = (string) wkpGet('/en/walk-in')->assertOk()->getContent();

    $regional = strpos($html, '<h2>'.e(__('walk_in.regional', [], 'en')).'</h2>');
    $woreda = strpos($html, '<h2 lang="en">Synthetic woreda</h2>');
    expect($regional)->toBeInt()
        ->and($woreda)->toBeGreaterThan($regional)
        ->and(substr_count($html, 'data-walk-in="point"'))->toBe(2)
        ->and($html)->toContain('<h3 lang="en">Synthetic regional office</h3>')
        ->and($html)->toContain('<dd>Monday, Wednesday, Saturday</dd>')
        ->and($html)->toContain('<dd>09:00 to 12:30, Addis Ababa time, 24-hour clock</dd>')
        ->and($html)->toContain('<dd lang="en">Synthetic kebele</dd>')
        ->and($html)->toContain('<dd>Monday to Friday</dd>')
        ->and($html)->toContain('<dd>08:30 to 17:00, Addis Ababa time, 24-hour clock</dd>');
});

it('gives the days as runs in the page language', function (array $days, string $expected) {
    app()->setLocale('en');

    expect(WalkInPage::days($days))->toBe($expected);
})->with([
    'one day' => [[3], 'Wednesday'],
    'two days in a row' => [[1, 2], 'Monday, Tuesday'],
    'weekdays' => [[5, 4, 3, 2, 1], 'Monday to Friday'],
    'a run and a day' => [[1, 2, 3, 6], 'Monday to Wednesday, Saturday'],
    'every day, repeated' => [[7, 1, 2, 3, 4, 5, 6, 1], 'Monday to Sunday'],
]);

it('shows the confirmed public holidays of the next 30 days, in the page calendar', function () {
    DB::insert(
        'INSERT INTO sla.holidays (name_key, gregorian_date, eth_year, entered_by, confirmed_by, confirmed_at) VALUES (?, ?::date, 2019, ?, ?, now())',
        ['sla.holiday.wkp_soon', wkpDay(3), $this->staffer, $this->staff('Confirmed Wkp')],
    );
    DB::insert(
        'INSERT INTO sla.holidays (name_key, gregorian_date, eth_year, entered_by) VALUES (?, ?::date, 2019, ?)',
        ['sla.holiday.wkp_unconfirmed', wkpDay(5), $this->staffer],
    );

    $html = (string) wkpGet('/am/walk-in')->assertOk()->getContent();
    $composer = app(LetterComposer::class);

    expect($html)->toContain('data-walk-in="closed"')
        ->and($html)->toContain('<li>'.e($composer->day(wkpDay(3), 'am')).'</li>')
        ->and($html)->not->toContain('<li>'.e($composer->day(wkpDay(5), 'am')).'</li>')
        ->and($html)->toContain('<html lang="am">');
});

it('is linked from "How to file now" and from the rights list', function () {
    expect((string) wkpGet('/en/file')->getContent())->toContain('<li data-way="walk-in">'.e(__('file.ways.walk_in', [], 'en')).' <a href="'.url('/en/walk-in').'">')
        ->and((string) wkpGet('/en/rights')->getContent())->toContain('<a href="'.url('/en/walk-in').'">'.e(__('walk_in.title', [], 'en')).'</a>');
});
