<?php

/*
 * Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Filament/Support/CalendarDate.php.
 * Changes: uses App\Support\Calendar; adds forExport(), which gives the
 * ISO 8601 value and the Ethiopian date as separate columns (i18n.md
 * §6.1) (port-list.md part 1).
 */

namespace App\Filament\Support;

use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;

/**
 * Dual-calendar dates for staff tables and detail views (i18n.md §6.1:
 * the staff site shows both calendars):
 *
 *     TextColumn::make('created_at')->formatStateUsing(CalendarDate::format(withTime: true))
 */
final class CalendarDate
{
    /**
     * @return Closure(mixed): ?string
     */
    public static function format(bool $withTime = false): Closure
    {
        return function (mixed $state) use ($withTime): ?string {
            if ($state === null || $state === '') {
                return null;
            }

            $date = $state instanceof DateTimeInterface ? $state : CarbonImmutable::parse((string) $state);

            return app(EthiopianCalendar::class)->format($date, withTime: $withTime);
        };
    }

    /**
     * An export carries the ISO 8601 Gregorian value and the Ethiopian date
     * as separate columns, never one combined text (i18n.md §6.1).
     *
     * @return array{iso: ?string, ethiopian: ?string}
     */
    public static function forExport(?DateTimeInterface $date): array
    {
        if ($date === null) {
            return ['iso' => null, 'ethiopian' => null];
        }

        return [
            'iso' => CarbonImmutable::instance($date)->toIso8601String(),
            'ethiopian' => app(EthiopianCalendar::class)->formatEthiopian($date),
        ];
    }
}
