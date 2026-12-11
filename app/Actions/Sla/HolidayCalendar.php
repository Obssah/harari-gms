<?php

namespace App\Actions\Sla;

use App\Domain\Sla\HolidayChangeRefused;
use App\Domain\Sla\HolidayNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * The holiday calendar behind screen D07 (issue #287; sla-escalation.md
 * §6), over the holiday functions of issue #121. A fixed holiday is an
 * Ethiopian month and day that counts every year; a movable one is one
 * Gregorian date. Only confirmed holidays count for the clocks, and a
 * second content owner confirms what one entered or moved. Past dates are
 * read-only. Any staff member may read the calendar.
 */
final class HolidayCalendar
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * The holidays of an Ethiopian year that are still in the calendar,
     * by date: every fixed one, on its date in that year, and the movable
     * ones of that year.
     *
     * @return list<array{id: string, name_key: string, kind: string, eth_month: ?int, eth_day: ?int, date: string, confirmed: bool, entered_by_name: ?string, confirmed_by_name: ?string, editable: bool}>
     */
    public function year(StaffUser $user, int $ethiopianYear): array
    {
        if ($ethiopianYear < 2000 || $ethiopianYear > 2100) {
            throw new InvalidArgumentException('The calendar covers Ethiopian years 2000 to 2100.');
        }

        /** @var list<object{id: string, name_key: string, eth_month: ?int, eth_day: ?int, date: string, confirmed: bool, entered_by_name: ?string, confirmed_by_name: ?string, editable: bool}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT h.id, h.name_key, h.eth_month, h.eth_day,
                    coalesce(h.gregorian_date, sla.gregorian_of(?, h.eth_month, h.eth_day))::text AS date,
                    h.confirmed_at IS NOT NULL AS confirmed, e.name AS entered_by_name, c.name AS confirmed_by_name,
                    h.gregorian_date IS NULL OR h.gregorian_date >= sla.local_today() AS editable
             FROM sla.holidays h
             LEFT JOIN access.staff_users e ON e.id = h.entered_by
             LEFT JOIN access.staff_users c ON c.id = h.confirmed_by
             WHERE h.removed_at IS NULL AND (h.eth_year = ? OR h.eth_month IS NOT NULL)
             ORDER BY 5, h.name_key',
            [$ethiopianYear, $ethiopianYear],
        ));

        return array_map(fn (object $r): array => [
            'id' => $r->id, 'name_key' => $r->name_key, 'kind' => $r->eth_month === null ? 'movable' : 'fixed',
            'eth_month' => $r->eth_month, 'eth_day' => $r->eth_day, 'date' => $r->date, 'confirmed' => $r->confirmed,
            'entered_by_name' => $r->entered_by_name, 'confirmed_by_name' => $r->confirmed_by_name, 'editable' => $r->editable,
        ], $rows);
    }

    /**
     * A holiday on the same Ethiopian month and day every year (months 1 to 12).
     *
     * @return string the holiday's id
     *
     * @throws HolidayChangeRefused|InvalidArgumentException
     */
    public function enterFixed(StaffUser $owner, string $nameKey, int $month, int $day, ?string $sourceIp = null): string
    {
        return (string) $this->call($owner, fn (): mixed => DB::scalar(
            'SELECT sla.enter_holiday(?, ?, ?, NULL, ?::inet)',
            [$nameKey, $month, $day, $sourceIp],
        ));
    }

    /**
     * A holiday on one Gregorian date (Y-m-d), today or later.
     *
     * @return string the holiday's id
     *
     * @throws HolidayChangeRefused|InvalidArgumentException
     */
    public function enterMovable(StaffUser $owner, string $nameKey, string $date, ?string $sourceIp = null): string
    {
        return (string) $this->call($owner, fn (): mixed => DB::scalar(
            'SELECT sla.enter_holiday(?, NULL, NULL, ?::date, ?::inet)',
            [$nameKey, self::day($date), $sourceIp],
        ));
    }

    /** @throws HolidayChangeRefused|HolidayNotFound|InvalidArgumentException */
    public function confirm(StaffUser $owner, string $holidayId, ?string $sourceIp = null): void
    {
        $this->call($owner, fn (): mixed => DB::select('SELECT sla.confirm_holiday(?::uuid, ?::inet)', [self::id($holidayId), $sourceIp]));
    }

    /**
     * Moves a movable holiday (a moon-sighting correction); the new date
     * needs a second person again.
     *
     * @throws HolidayChangeRefused|HolidayNotFound|InvalidArgumentException
     */
    public function move(StaffUser $owner, string $holidayId, string $date, ?string $sourceIp = null): void
    {
        $this->call($owner, fn (): mixed => DB::select(
            'SELECT sla.move_holiday(?::uuid, ?::date, ?::inet)',
            [self::id($holidayId), self::day($date), $sourceIp],
        ));
    }

    /** @throws HolidayChangeRefused|HolidayNotFound|InvalidArgumentException */
    public function remove(StaffUser $owner, string $holidayId, ?string $sourceIp = null): void
    {
        $this->call($owner, fn (): mixed => DB::select('SELECT sla.remove_holiday(?::uuid, ?::inet)', [self::id($holidayId), $sourceIp]));
    }

    /** @param  \Closure(): mixed  $callback */
    private function call(StaffUser $owner, \Closure $callback): mixed
    {
        try {
            return StaffContext::run($owner->id, $callback);
        } catch (QueryException $e) {
            throw self::refusal($e);
        }
    }

    private static function id(string $holidayId): string
    {
        if (preg_match(self::UUID, $holidayId) !== 1) {
            throw new HolidayNotFound('No holiday in the calendar has that id.');
        }

        return $holidayId;
    }

    private static function day(string $date): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('A holiday date is a day written as YYYY-MM-DD.');
        }

        return $date;
    }

    private static function refusal(QueryException $e): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            '42501' => new HolidayChangeRefused(str_contains($message, 'second person')
                ? 'A second content owner confirms a holiday; not the person who entered or moved it.'
                : 'Only a content owner keeps the holiday calendar.', previous: $e),
            'P0002' => new HolidayNotFound('No holiday in the calendar has that id.', previous: $e),
            '55000' => new InvalidArgumentException('Past dates are read-only.', previous: $e),
            '23505' => new InvalidArgumentException('That holiday is already in the calendar on that date.', previous: $e),
            '22023', '23514' => new InvalidArgumentException(
                'A holiday needs a name key sla.holiday.<name>, and either a month 1 to 12 and a day 1 to 30, or a date; only a movable holiday moves.',
                previous: $e,
            ),
            default => $e,
        };
    }
}
