<?php

use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| Case references carry the Ethiopian year from cases.ethiopian_year() in
| the database (#66); pages show dates with the PHP calendar (#90). Both
| must agree, above all around New Year and the 21:00 UTC day boundary.
*/

it('gives the same Ethiopian year in PHP and in the database around every New Year from 2023 to 2032', function () {
    $calendar = app(EthiopianCalendar::class);

    foreach (range(2023, 2032) as $year) {
        foreach (['09-10', '09-11', '09-12', '09-13'] as $day) {
            foreach (['20:59:59', '21:00:00'] as $time) {
                $at = CarbonImmutable::parse("{$year}-{$day} {$time}", 'UTC');
                $sql = DB::scalar('SELECT cases.ethiopian_year(?::timestamptz)', [$at->toIso8601String()]);

                expect($sql)->toBe($calendar->toEthiopian($at)->year, $at->toIso8601String());
            }
        }
    }
});
