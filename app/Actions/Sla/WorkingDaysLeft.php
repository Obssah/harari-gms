<?php

namespace App\Actions\Sla;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * How many working days a running clock has left, for the deadline tiles
 * of the case workspace (screen C05; issue #1179): the days after today
 * up to and including the due day, Monday to Friday, without the
 * confirmed holidays (SLA design §6; sla.holiday_dates), in Addis Ababa.
 * 0 on the due day; below 0 once it has passed, by the working days since.
 */
final class WorkingDaysLeft
{
    public const ZONE = 'Africa/Addis_Ababa';

    /** sla.holiday_dates reads at most 1,100 days; no clock runs that long. */
    private const MAX_DAYS = 1000;

    public function handle(StaffUser $user, string $dueAt): int
    {
        $today = CarbonImmutable::now(self::ZONE)->startOfDay();
        $due = CarbonImmutable::parse($dueAt)->setTimezone(self::ZONE)->startOfDay();
        [$from, $to, $sign] = $due->greaterThanOrEqualTo($today) ? [$today, $due, 1] : [$due, $today, -1];
        if ($from->equalTo($to)) {
            return 0;
        }
        $to = $to->min($from->addDays(self::MAX_DAYS));

        /** @var list<string> $holidays */
        $holidays = StaffContext::run($user->id, function () use ($from, $to): array {
            /** @var list<object{d: string}> $rows */
            $rows = DB::select(
                'SELECT h.d::text AS d FROM sla.holiday_dates(?::date, ?::date) AS h(d)',
                [$from->addDay()->toDateString(), $to->toDateString()],
            );

            return array_map(fn (object $row): string => $row->d, $rows);
        });

        return $sign * self::count($from, $to, $holidays);
    }

    /**
     * The working days d with $from < d <= $to: Monday to Friday, and not
     * one of $holidays (Y-m-d).
     *
     * @param  list<string>  $holidays
     */
    public static function count(CarbonImmutable $from, CarbonImmutable $to, array $holidays): int
    {
        $off = array_flip($holidays);
        $days = 0;
        for ($day = $from->addDay(); $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            if ($day->isoWeekday() <= 5 && ! isset($off[$day->toDateString()])) {
                $days++;
            }
        }

        return $days;
    }
}
