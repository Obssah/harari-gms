<?php

namespace App\Actions\Sla;

use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The confirmed holidays between two days, as local Y-m-d dates, for the
 * working-day clocks (DeadlineCalculator; sla-escalation.md §6). Read
 * through sla.holiday_dates(), which turns fixed Ethiopian dates into
 * Gregorian ones and leaves out unconfirmed and removed rows.
 */
final class HolidayDates
{
    /**
     * @return list<string>
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $zone = EthiopianCalendar::timezone();
        $days = DB::scalar(
            "SELECT coalesce(string_agg(d::text, ',' ORDER BY d), '') FROM sla.holiday_dates(?::date, ?::date) d",
            [$from->setTimezone($zone)->toDateString(), $to->setTimezone($zone)->toDateString()],
        );

        return is_string($days) && $days !== '' ? explode(',', $days) : [];
    }
}
