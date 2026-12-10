<?php

namespace App\Domain\Sla;

use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Deadlines for the SLA clocks (SLA design §2).
 *
 * - Instants are UTC; days are local days in Africa/Addis_Ababa (§2.1).
 * - Day 1 is the day after the clock starts. A clock ends at 23:59:59 local
 *   time on its last day; a working-day clock on its last working day.
 * - Paused time is counted to the second, overlapping pauses once (§2.2).
 *   A calendar deadline moves by the paused time and then rounds up to the
 *   end of that local day. A working-day deadline moves by the working days
 *   the pauses covered, rounded up.
 * - Working days are Monday to Friday minus confirmed holidays (§6, A28).
 */
final class DeadlineCalculator
{
    private const DAY = 86400;

    private readonly string $timezone;

    public function __construct(?string $timezone = null)
    {
        $this->timezone = $timezone ?? EthiopianCalendar::timezone();
    }

    /**
     * @param  list<Pause>  $pauses
     * @param  list<string>  $holidays  local dates, Y-m-d (Gregorian)
     * @param  CarbonImmutable|null  $now  the end of any pause still running
     */
    public function due(
        CarbonImmutable $startedAt,
        ClockUnit $unit,
        int $days,
        array $pauses = [],
        array $holidays = [],
        ?CarbonImmutable $now = null,
    ): Deadline {
        if ($days < 1) {
            throw new InvalidArgumentException('A clock runs for at least one day.');
        }

        $intervals = self::merge($pauses, $startedAt, $now);
        $paused = self::total($intervals);
        $start = $startedAt->setTimezone($this->timezone);

        if ($unit === ClockUnit::CalendarDays) {
            $base = $start->startOfDay()->addDays($days)->endOfDay()->startOfSecond();
            $due = $paused === 0 ? $base : $base->addSeconds($paused)->endOfDay()->startOfSecond();

            return new Deadline($base->utc(), $due->utc(), $paused);
        }

        $holidaySet = array_fill_keys($holidays, true);
        $base = $this->addWorkingDays($start, $days, $holidaySet);
        $covered = $this->workingSecondsIn($intervals, $holidaySet);
        $extra = intdiv($covered + self::DAY - 1, self::DAY);
        $due = $extra === 0 ? $base : $this->addWorkingDays($base, $extra, $holidaySet);

        return new Deadline($base->utc(), $due->utc(), $paused);
    }

    /**
     * Paused seconds between $from and $until, overlaps counted once.
     *
     * @param  list<Pause>  $pauses
     */
    public static function pausedSeconds(array $pauses, CarbonImmutable $from, CarbonImmutable $until): int
    {
        $total = 0;
        foreach (self::merge($pauses, $from, $until) as [$start, $end]) {
            $total += max(0, min($end, $until->getTimestamp()) - $start);
        }

        return $total;
    }

    /**
     * Pauses as merged [start, end] Unix-second intervals, clipped to the
     * clock's start.
     *
     * @param  list<Pause>  $pauses
     * @return list<array{int, int}>
     */
    private static function merge(array $pauses, CarbonImmutable $from, ?CarbonImmutable $now): array
    {
        $intervals = [];
        foreach ($pauses as $pause) {
            $end = $pause->to ?? $now
                ?? throw new InvalidArgumentException('A running pause needs the current time.');
            $start = max($pause->from->getTimestamp(), $from->getTimestamp());
            if ($end->getTimestamp() > $start) {
                $intervals[] = [$start, $end->getTimestamp()];
            }
        }
        usort($intervals, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $merged = [];
        foreach ($intervals as [$start, $end]) {
            $last = array_key_last($merged);
            if ($last !== null && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }

    /**
     * @param  list<array{int, int}>  $intervals
     */
    private static function total(array $intervals): int
    {
        return array_sum(array_map(fn (array $i): int => $i[1] - $i[0], $intervals));
    }

    /**
     * The end (23:59:59 local) of the $count-th working day after $from's day.
     *
     * @param  array<string, true>  $holidays
     */
    private function addWorkingDays(CarbonImmutable $from, int $count, array $holidays): CarbonImmutable
    {
        $day = $from->setTimezone($this->timezone)->startOfDay();
        while ($count > 0) {
            $day = $day->addDay();
            if ($this->isWorkingDay($day, $holidays)) {
                $count--;
            }
        }

        return $day->endOfDay()->startOfSecond();
    }

    /**
     * Seconds of the intervals that fall on local working days.
     *
     * @param  list<array{int, int}>  $intervals
     * @param  array<string, true>  $holidays
     */
    private function workingSecondsIn(array $intervals, array $holidays): int
    {
        $total = 0;
        foreach ($intervals as [$start, $end]) {
            $day = CarbonImmutable::createFromTimestamp($start, $this->timezone)->startOfDay();
            while ($day->getTimestamp() < $end) {
                $next = $day->addDay();
                if ($this->isWorkingDay($day, $holidays)) {
                    $total += min($end, $next->getTimestamp()) - max($start, $day->getTimestamp());
                }
                $day = $next;
            }
        }

        return $total;
    }

    /**
     * @param  array<string, true>  $holidays
     */
    private function isWorkingDay(CarbonImmutable $day, array $holidays): bool
    {
        return $day->dayOfWeekIso <= 5 && ! isset($holidays[$day->format('Y-m-d')]);
    }
}
