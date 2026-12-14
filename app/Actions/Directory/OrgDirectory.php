<?php

namespace App\Actions\Directory;

use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Directory\DirectoryCodeTaken;
use App\Domain\Directory\DirectoryEntryNotFound;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The organisation directory behind screen D01 (issue #293): offices, their
 * units, the positions in a unit with their line managers, and the
 * officials who hold them (issue #86). A content owner adds and changes
 * them; codes never change, and a unit stays in its office and a position
 * in its unit. Only an administrator links an official to a staff account,
 * never one involving their own. Moving an official, linking one or
 * changing a line manager recomputes the exclusions of open cases (issue
 * #226), so a reported official and their supervisor lose sight at once.
 * An administrator lists an official for filers to name (A09; ADR-0035),
 * with a step-up, or takes them off the list.
 */
final class OrgDirectory
{
    public const OFFICE_FIELDS = ['name', 'active'];

    public const UNIT_FIELDS = ['name', 'active'];

    public const POSITION_FIELDS = ['title', 'rank', 'parent_position_id', 'active'];

    public const OFFICIAL_FIELDS = ['position_id', 'display_name', 'active'];

    /** The step-up that lists an official for filers (ADR-0035). */
    public const SHOW_STEP_UP = 'directory.official_shown';

    private const REFUSED = 'Only a content owner keeps the organisation directory.';

    private const TAKEN = 'Another entry in the same place already has this code.';

    private const INVALID = 'An entry needs a code of 2 to 16 capitals, digits and hyphens, a name or title of 2 to 160 characters, '
        .'a rank of 1 to 20, and a woreda, office, unit, position or line manager that exists; a position cannot report to itself.';

    /**
     * The whole tree, each level active first, then by code: offices, their
     * units, the units' positions and the positions' officials.
     *
     * @return list<array{id: string, code: string, name: string, woreda_id: ?string, woreda_name: ?string, active: bool, translated: array<string, array<string, bool>>, units: list<array{id: string, code: string, name: string, active: bool, translated: array<string, array<string, bool>>, positions: list<array{id: string, code: string, title: string, rank: int, parent_position_id: ?string, active: bool, translated: array<string, array<string, bool>>, officials: list<array{id: string, display_name: string, active: bool, shown_to_citizens: bool, staff_user_id: ?string, staff_name: ?string}>}>}>}>
     */
    public function tree(StaffUser $user): array
    {
        $office = DirectoryTable::translatedSql('directory.offices', 'o', ['name' => 'name']);
        $unit = DirectoryTable::translatedSql('directory.units', 'u', ['name' => 'name']);
        $position = DirectoryTable::translatedSql('directory.positions', 'p', ['title' => 'title']);

        /** @var array{0: list<object{id: string, code: string, name: string, woreda_id: ?string, woreda_name: ?string, active: bool, current: string}>, 1: list<object{id: string, office_id: string, code: string, name: string, active: bool, current: string}>, 2: list<object{id: string, unit_id: string, code: string, title: string, rank: int, parent_position_id: ?string, active: bool, current: string}>, 3: list<object{id: string, position_id: string, display_name: string, active: bool, shown_to_citizens: bool, staff_user_id: ?string, staff_name: ?string}>} $rows */
        $rows = StaffContext::run($user->id, fn (): array => [
            DB::select("SELECT o.id, o.code, o.name, o.woreda_id, w.name AS woreda_name, o.active, {$office} AS current
                          FROM directory.offices o LEFT JOIN directory.woredas w ON w.id = o.woreda_id
                         ORDER BY o.active DESC, o.code"),
            DB::select("SELECT u.id, u.office_id, u.code, u.name, u.active, {$unit} AS current
                          FROM directory.units u ORDER BY u.active DESC, u.code"),
            DB::select("SELECT p.id, p.unit_id, p.code, p.title, p.rank, p.parent_position_id, p.active, {$position} AS current
                          FROM directory.positions p ORDER BY p.active DESC, p.code"),
            DB::select('SELECT f.id, f.position_id, f.display_name, f.active, f.shown_to_citizens, f.staff_user_id, s.name AS staff_name
                          FROM directory.officials f LEFT JOIN access.staff_users s ON s.id = f.staff_user_id
                         ORDER BY f.active DESC, f.display_name, f.id'),
        ]);

        $officials = [];
        foreach ($rows[3] as $f) {
            $officials[$f->position_id][] = [
                'id' => $f->id, 'display_name' => $f->display_name, 'active' => $f->active,
                'shown_to_citizens' => $f->shown_to_citizens, 'staff_user_id' => $f->staff_user_id, 'staff_name' => $f->staff_name,
            ];
        }
        $positions = [];
        foreach ($rows[2] as $p) {
            $positions[$p->unit_id][] = [
                'id' => $p->id, 'code' => $p->code, 'title' => $p->title, 'rank' => $p->rank,
                'parent_position_id' => $p->parent_position_id, 'active' => $p->active,
                'translated' => DirectoryTable::translated($p->current, ['title']),
                'officials' => $officials[$p->id] ?? [],
            ];
        }
        $units = [];
        foreach ($rows[1] as $u) {
            $units[$u->office_id][] = [
                'id' => $u->id, 'code' => $u->code, 'name' => $u->name, 'active' => $u->active,
                'translated' => DirectoryTable::translated($u->current, ['name']),
                'positions' => $positions[$u->id] ?? [],
            ];
        }

        return array_map(fn (object $o): array => [
            'id' => $o->id, 'code' => $o->code, 'name' => $o->name, 'woreda_id' => $o->woreda_id, 'woreda_name' => $o->woreda_name,
            'active' => $o->active, 'translated' => DirectoryTable::translated($o->current, ['name']),
            'units' => $units[$o->id] ?? [],
        ], $rows[0]);
    }

    /**
     * @param  ?string  $woredaId  null for a regional office
     * @return string the new office's id
     *
     * @throws DirectoryChangeRefused|DirectoryCodeTaken|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function addOffice(StaffUser $contentOwner, string $code, string $name, ?string $woredaId = null): string
    {
        if ($woredaId !== null) {
            DirectoryTable::id($woredaId, 'No such woreda.');
        }

        return $this->insert($contentOwner, 'INSERT INTO directory.offices (code, name, woreda_id) VALUES (?, ?, ?::uuid) RETURNING id', [trim($code), trim($name), $woredaId]);
    }

    /**
     * @param  array<string, string|bool|null>  $changes  some of OFFICE_FIELDS
     *
     * @throws DirectoryChangeRefused|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function changeOffice(StaffUser $contentOwner, string $officeId, array $changes): void
    {
        $this->update($contentOwner, 'offices', self::OFFICE_FIELDS, $officeId, $changes, 'No such office.');
    }

    /**
     * @return string the new unit's id
     *
     * @throws DirectoryChangeRefused|DirectoryCodeTaken|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function addUnit(StaffUser $contentOwner, string $officeId, string $code, string $name): string
    {
        DirectoryTable::id($officeId, 'No such office.');

        return $this->insert($contentOwner, 'INSERT INTO directory.units (office_id, code, name) VALUES (?::uuid, ?, ?) RETURNING id', [$officeId, trim($code), trim($name)]);
    }

    /**
     * @param  array<string, string|bool|null>  $changes  some of UNIT_FIELDS
     *
     * @throws DirectoryChangeRefused|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function changeUnit(StaffUser $contentOwner, string $unitId, array $changes): void
    {
        $this->update($contentOwner, 'units', self::UNIT_FIELDS, $unitId, $changes, 'No such unit.');
    }

    /**
     * @param  int  $rank  1 to 20; higher is more senior
     * @param  ?string  $parentPositionId  the line manager's position
     * @return string the new position's id
     *
     * @throws DirectoryChangeRefused|DirectoryCodeTaken|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function addPosition(StaffUser $contentOwner, string $unitId, string $code, string $title, int $rank, ?string $parentPositionId = null): string
    {
        DirectoryTable::id($unitId, 'No such unit.');
        if ($parentPositionId !== null) {
            DirectoryTable::id($parentPositionId, 'No such line manager position.');
        }

        return $this->insert(
            $contentOwner,
            'INSERT INTO directory.positions (unit_id, code, title, rank, parent_position_id) VALUES (?::uuid, ?, ?, ?, ?::uuid) RETURNING id',
            [$unitId, trim($code), trim($title), $rank, $parentPositionId],
        );
    }

    /**
     * @param  array<string, string|int|bool|null>  $changes  some of POSITION_FIELDS
     *
     * @throws DirectoryChangeRefused|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function changePosition(StaffUser $contentOwner, string $positionId, array $changes): void
    {
        $this->update($contentOwner, 'positions', self::POSITION_FIELDS, $positionId, $changes, 'No such position.');
    }

    /**
     * @return string the new official's id
     *
     * @throws DirectoryChangeRefused|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function addOfficial(StaffUser $contentOwner, string $positionId, string $displayName): string
    {
        DirectoryTable::id($positionId, 'No such position.');

        return $this->insert($contentOwner, 'INSERT INTO directory.officials (position_id, display_name) VALUES (?::uuid, ?) RETURNING id', [$positionId, trim($displayName)]);
    }

    /**
     * @param  array<string, string|bool|null>  $changes  some of OFFICIAL_FIELDS
     *
     * @throws DirectoryChangeRefused|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function changeOfficial(StaffUser $contentOwner, string $officialId, array $changes): void
    {
        $this->update($contentOwner, 'officials', self::OFFICIAL_FIELDS, $officialId, $changes, 'No such official.');
    }

    /**
     * An administrator links an official to a staff account, or unlinks it
     * (null); never a link that involves their own account.
     *
     * @throws DirectoryChangeRefused|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function linkOfficial(StaffUser $administrator, string $officialId, ?string $staffUserId, ?string $sourceIp = null): void
    {
        DirectoryTable::id($officialId, 'No such official.');
        if ($staffUserId !== null && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $staffUserId) !== 1) {
            throw new InvalidArgumentException('No such active staff account.');
        }

        try {
            StaffContext::run($administrator->id, fn (): array => DB::select(
                'SELECT directory.link_official(?::uuid, ?::uuid, ?::inet)',
                [$officialId, $staffUserId, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '42501' => new DirectoryChangeRefused(str_contains((string) ($e->errorInfo[2] ?? $e->getMessage()), 'their own account')
                    ? 'An administrator cannot change a link that involves their own account.'
                    : 'Only an administrator links an official to a staff account.', previous: $e),
                'P0002' => new DirectoryEntryNotFound('No such official.', previous: $e),
                '22023' => new InvalidArgumentException('No such active staff account.', previous: $e),
                '23505' => new InvalidArgumentException('That staff account is already linked to another official.', previous: $e),
                default => $e,
            };
        }
    }

    /**
     * An administrator lists an official for filers to name (a step-up), or
     * takes them off the list (none). Only an active official is listed.
     *
     * @return bool false when the official was already so
     *
     * @throws DirectoryChangeRefused|DirectoryEntryNotFound|StepUpRequired|InvalidArgumentException
     */
    public function showToCitizens(StaffUser $administrator, string $officialId, bool $shown, ?string $sourceIp = null): bool
    {
        DirectoryTable::id($officialId, 'No such official.');

        try {
            return StaffContext::run($administrator->id, fn (): bool => (bool) DB::scalar(
                'SELECT directory.show_official_to_citizens(?::uuid, ?, ?::inet)',
                [$officialId, $shown, $sourceIp],
            ));
        } catch (QueryException $e) {
            $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

            throw match ($e->getCode()) {
                '42501' => str_contains($message, 'step-up required')
                    ? new StepUpRequired(self::SHOW_STEP_UP, null)
                    : new DirectoryChangeRefused('Only an administrator lists an official for citizens.', previous: $e),
                'P0002' => new DirectoryEntryNotFound('No such official.', previous: $e),
                '22023' => new InvalidArgumentException('Only an active official is listed for citizens.', previous: $e),
                default => $e,
            };
        }
    }

    /** @param  list<string|int|null>  $bindings */
    private function insert(StaffUser $contentOwner, string $sql, array $bindings): string
    {
        return (string) DirectoryTable::write($contentOwner, fn (): mixed => DB::scalar($sql, $bindings), self::REFUSED, self::TAKEN, self::INVALID);
    }

    /**
     * @param  list<string>  $fields
     * @param  array<string, string|int|bool|null>  $changes
     */
    private function update(StaffUser $contentOwner, string $table, array $fields, string $id, array $changes, string $notFound): void
    {
        [$sets, $values] = DirectoryTable::changes($fields, $changes, $id, $notFound);
        $updated = DirectoryTable::write($contentOwner, fn (): mixed => DB::update(
            "UPDATE directory.{$table} SET {$sets} WHERE id = ?::uuid",
            $values,
        ), self::REFUSED, self::TAKEN, self::INVALID);

        if ($updated === 0) {
            throw new DirectoryEntryNotFound($notFound);
        }
    }
}
