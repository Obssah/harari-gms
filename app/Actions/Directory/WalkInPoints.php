<?php

namespace App\Actions\Directory;

use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Directory\DirectoryCodeTaken;
use App\Domain\Directory\DirectoryEntryNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Walk-in locations (screen A29 for the citizen, kept on D01; issue #350;
 * Q135): an office, optionally the kebele where its desk is, the days of
 * the week (1 Monday to 7 Sunday) and the opening and closing times in
 * Addis Ababa. There is no free text: the names shown are the office,
 * woreda and kebele names, already translated. A content owner adds and
 * changes them; the office and kebele of a point never change, and a
 * point is made inactive rather than deleted.
 */
final class WalkInPoints
{
    private const REFUSED = 'Only a content owner keeps the walk-in locations.';

    private const TAKEN = 'This office already has a walk-in location at this kebele.';

    private const INVALID = 'A walk-in location needs an office that exists, a kebele in its woreda if any, '
        .'one or more days from 1 (Monday) to 7 (Sunday), and an opening time before the closing time, as HH:MM.';

    private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/';

    /**
     * Every point, active first, by office code and kebele code, with the
     * English names, for D01.
     *
     * @return list<array{id: string, office_id: string, office_code: string, office_name: string, kebele_id: ?string, kebele_name: ?string, days: list<int>, opens: string, closes: string, active: bool}>
     */
    public function list(StaffUser $user): array
    {
        /** @var list<object{id: string, office_id: string, office_code: string, office_name: string, kebele_id: ?string, kebele_name: ?string, days: string, opens: string, closes: string, active: bool}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "SELECT p.id, p.office_id, o.code AS office_code, o.name AS office_name, p.kebele_id, k.name AS kebele_name,
                    array_to_string(ARRAY(SELECT DISTINCT d FROM unnest(p.days) AS d ORDER BY d), ',') AS days,
                    to_char(p.opens, 'HH24:MI') AS opens, to_char(p.closes, 'HH24:MI') AS closes, p.active
               FROM directory.walk_in_points p
               JOIN directory.offices o ON o.id = p.office_id
               LEFT JOIN directory.kebeles k ON k.id = p.kebele_id
              ORDER BY p.active DESC, o.code, k.code NULLS FIRST",
        ));

        return array_map(fn (object $row): array => [
            'id' => $row->id,
            'office_id' => $row->office_id,
            'office_code' => $row->office_code,
            'office_name' => $row->office_name,
            'kebele_id' => $row->kebele_id,
            'kebele_name' => $row->kebele_name,
            'days' => array_map(intval(...), explode(',', $row->days)),
            'opens' => $row->opens,
            'closes' => $row->closes,
            'active' => $row->active,
        ], $rows);
    }

    /**
     * @param  list<int>  $days  1 (Monday) to 7 (Sunday)
     * @param  string  $opens  HH:MM, Addis Ababa
     * @param  string  $closes  HH:MM, after $opens
     * @return string the new point's id
     *
     * @throws DirectoryChangeRefused|DirectoryCodeTaken|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function add(StaffUser $contentOwner, string $officeId, ?string $kebeleId, array $days, string $opens, string $closes): string
    {
        DirectoryTable::id($officeId, 'No such office.');
        if ($kebeleId !== null) {
            DirectoryTable::id($kebeleId, 'No such kebele.');
        }

        return (string) DirectoryTable::write($contentOwner, fn (): mixed => DB::scalar(
            'INSERT INTO directory.walk_in_points (office_id, kebele_id, days, opens, closes)
             VALUES (?::uuid, ?::uuid, ?::smallint[], ?::time, ?::time) RETURNING id',
            [$officeId, $kebeleId, self::days($days), self::time($opens), self::time($closes)],
        ), self::REFUSED, self::TAKEN, self::INVALID);
    }

    /**
     * @param  array{days?: list<int>, opens?: string, closes?: string, active?: bool}  $changes
     *
     * @throws DirectoryChangeRefused|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function change(StaffUser $contentOwner, string $pointId, array $changes): void
    {
        DirectoryTable::id($pointId, 'No such walk-in location.');
        $sets = [];
        $values = [];
        if (array_key_exists('days', $changes)) {
            $sets[] = 'days = ?::smallint[]';
            $values[] = self::days($changes['days']);
        }
        foreach (['opens', 'closes'] as $field) {
            if (array_key_exists($field, $changes)) {
                $sets[] = "{$field} = ?::time";
                $values[] = self::time($changes[$field]);
            }
        }
        if (array_key_exists('active', $changes)) {
            $sets[] = 'active = ?';
            $values[] = $changes['active'];
        }
        if ($sets === []) {
            throw new InvalidArgumentException(self::INVALID);
        }
        $values[] = $pointId;

        $updated = DirectoryTable::write($contentOwner, fn (): mixed => DB::update(
            'UPDATE directory.walk_in_points SET '.implode(', ', $sets).' WHERE id = ?::uuid',
            $values,
        ), self::REFUSED, self::TAKEN, self::INVALID);

        if ($updated === 0) {
            throw new DirectoryEntryNotFound('No such walk-in location.');
        }
    }

    /**
     * The days as a sorted array literal without repeats; the table's check
     * refuses an empty list and a day outside 1 to 7.
     *
     * @param  list<int>  $days
     */
    private static function days(array $days): string
    {
        $days = array_values(array_unique($days));
        sort($days);

        return '{'.implode(',', $days).'}';
    }

    /** @throws InvalidArgumentException */
    private static function time(string $time): string
    {
        if (preg_match(self::TIME, $time) !== 1) {
            throw new InvalidArgumentException(self::INVALID);
        }

        return $time;
    }
}
