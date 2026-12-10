<?php

/*
 * Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:tests/Feature/Calendar/EthiopianCalendarTest.php.
 * Changes: runs as a unit test with no database; GMS formats (i18n.md
 * §6.1); the calendar order comes from config; the Blade component,
 * directive and public-page cases are dropped (no such views in the GMS);
 * the 21:00 UTC boundary, Pagume and export cases are added
 * (port-list.md part 1).
 */

use App\Filament\Support\CalendarDate;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;

function calendar(): EthiopianCalendar
{
    return app(EthiopianCalendar::class);
}

function utc(string $value): CarbonImmutable
{
    return CarbonImmutable::parse($value, 'UTC');
}

it('converts known dates to the Ethiopian calendar', function (string $gregorian, array $ethiopian) {
    expect(calendar()->toEthiopian(utc($gregorian))->toArray())
        ->toBe(['year' => $ethiopian[0], 'month' => $ethiopian[1], 'day' => $ethiopian[2]]);
})->with([
    'New Year 2019 E.C.' => ['2026-09-11 09:00', [2019, 1, 1]],
    'Pagume 6 in a leap year' => ['2027-09-11 09:00', [2019, 13, 6]],
    'New Year after the leap year' => ['2027-09-12 09:00', [2020, 1, 1]],
    'New Year 2016 E.C. (before a Gregorian leap year)' => ['2023-09-12 09:00', [2016, 1, 1]],
    'Pagume 6, 2015 E.C.' => ['2023-09-11 09:00', [2015, 13, 6]],
    'Genna (Ethiopian Christmas)' => ['2026-01-07 09:00', [2018, 4, 29]],
    'Gate 1A' => ['2026-12-10 09:00', [2019, 4, 1]],
]);

it('uses the day in Addis Ababa, not in UTC: the day turns at 21:00 UTC', function () {
    expect(calendar()->toEthiopian(utc('2026-09-10 20:59'))->toArray())->toBe(['year' => 2018, 'month' => 13, 'day' => 5])
        ->and(calendar()->toEthiopian(utc('2026-09-10 21:00'))->toArray())->toBe(['year' => 2019, 'month' => 1, 'day' => 1])
        ->and(calendar()->toEthiopian(utc('2026-09-10 22:30'))->toArray())->toBe(['year' => 2019, 'month' => 1, 'day' => 1]);
});

it('converts every day of two years there and back without drift', function () {
    $day = utc('2026-09-01 12:00');
    for ($i = 0; $i < 730; $i++, $day = $day->addDay()) {
        $ethiopian = calendar()->toEthiopian($day);
        expect(calendar()->toGregorian($ethiopian->year, $ethiopian->month, $ethiopian->day)->toDateString())
            ->toBe($day->setTimezone('Africa/Addis_Ababa')->toDateString());
    }
});

it('gives Pagume six days in the year before a Gregorian leap year, five otherwise', function () {
    expect(EthiopianCalendar::daysInMonth(2015, 13))->toBe(6)
        ->and(EthiopianCalendar::daysInMonth(2019, 13))->toBe(6)
        ->and(EthiopianCalendar::daysInMonth(2018, 13))->toBe(5)
        ->and(EthiopianCalendar::daysInMonth(2018, 4))->toBe(30);
});

it('rejects dates that do not exist', function (int $year, int $month, int $day) {
    calendar()->toGregorian($year, $month, $day);
})->with([
    'Pagume 6 in a common year' => [2018, 13, 6],
    'month 14' => [2019, 14, 1],
    'day 31' => [2019, 1, 31],
])->throws(InvalidArgumentException::class);

it('formats dates in each language, as i18n.md section 6.1 shows', function (string $locale, string $ethiopian, string $gregorian) {
    $date = utc('2026-10-19 09:00');

    expect(calendar()->formatEthiopian($date, $locale))->toBe($ethiopian)
        ->and(calendar()->formatGregorian($date, $locale))->toBe($gregorian);
})->with([
    'en' => ['en', 'Tikimt 9, 2019 EC', '19 Oct 2026'],
    'am' => ['am', 'ጥቅምት 9, 2019 ዓ.ም.', '19 ኦክቶ 2026'],
    'om' => ['om', 'Onkoloolessa 9, 2019 ALI', '19 Onk 2026'],
    'har falls back to am' => ['har', 'ጥቅምት 9, 2019 ዓ.ም.', '19 ኦክቶ 2026'],
]);

it('names all thirteen Ethiopian months and twelve Gregorian months in every shipped language', function (string $locale) {
    foreach (range(1, 13) as $month) {
        expect(__("common.month.ec.{$month}", [], $locale))->not->toStartWith('common.');
    }
    foreach (range(1, 12) as $month) {
        expect(__("common.month.gc.{$month}", [], $locale))->not->toStartWith('common.');
    }
})->with(['en', 'am', 'om', 'har']);

it('shows the Ethiopian date first with the Gregorian date in brackets by default', function () {
    expect(calendar()->format(utc('2026-10-19 09:00'), 'en'))->toBe('Tikimt 9, 2019 EC (19 Oct 2026)')
        ->and(calendar()->format(utc('2026-10-19 09:00'), 'en', withTime: true))->toBe('Tikimt 9, 2019 EC (19 Oct 2026), 12:00')
        ->and(calendar()->format(utc('2026-10-19 09:00'), 'am', withTime: true))->toBe('ጥቅምት 9, 2019 ዓ.ም. (19 ኦክቶ 2026)፣ 12:00');
});

it('follows the calendar order set in config', function () {
    config(['gms.calendar.primary' => EthiopianCalendar::GREGORIAN]);
    expect(calendar()->format(utc('2026-10-19 09:00'), 'en'))->toBe('19 Oct 2026 (Tikimt 9, 2019 EC)');

    config(['gms.calendar.show_secondary' => false]);
    expect(calendar()->format(utc('2026-10-19 09:00'), 'en'))->toBe('19 Oct 2026');

    config(['gms.calendar.primary' => 'julian', 'gms.calendar.show_secondary' => true]);
    expect(calendar()->format(utc('2026-10-19 09:00'), 'en'))->toBe('Tikimt 9, 2019 EC (19 Oct 2026)');
});

it('can show just one calendar on request', function () {
    expect(calendar()->format(utc('2026-10-19 09:00'), 'en', only: EthiopianCalendar::ETHIOPIAN))->toBe('Tikimt 9, 2019 EC');
});

it('gives the year in both calendars for footers', function () {
    expect(calendar()->years(utc('2026-10-19 09:00')))->toBe('2019 (2026)');
});

it('formats staff table cells in both calendars, and exports them as separate columns', function () {
    app()->setLocale('en');

    expect(CalendarDate::format(withTime: true)('2026-10-19T09:00:00Z'))->toBe('Tikimt 9, 2019 EC (19 Oct 2026), 12:00')
        ->and(CalendarDate::format()(null))->toBeNull()
        ->and(CalendarDate::forExport(utc('2026-10-19 09:00')))->toBe(['iso' => '2026-10-19T09:00:00+00:00', 'ethiopian' => 'Tikimt 9, 2019 EC'])
        ->and(CalendarDate::forExport(null))->toBe(['iso' => null, 'ethiopian' => null]);
});
