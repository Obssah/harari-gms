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
 * The geography behind screen D02: the region's woredas and their kebeles
 * (issue #86), which cases, offices and the citizen site's place picker use.
 * A content owner adds and changes them; codes never change and a kebele
 * stays in its woreda. A place is retired by making it inactive: the
 * citizen site stops offering it and no new or changed case may use it,
 * while cases already there keep it. Names are translated through the
 * reference translations (issue #100). ⚠ The official list comes from the
 * client (Q06); until then the data is synthetic (A08).
 */
final class Geography
{
    public const KINDS = ['urban', 'rural'];

    public const WOREDA_FIELDS = ['name', 'kind', 'active'];

    public const KEBELE_FIELDS = ['name', 'active'];

    private const REFUSED = 'Only a content owner keeps the geography.';

    /**
     * Every woreda, active ones first, then by code, with its kebele counts
     * and its approved translated names (issue #1237).
     *
     * @return list<array{id: string, code: string, name: string, kind: string, active: bool, kebeles: int, active_kebeles: int, translated: array<string, array<string, bool>>, names: array<string, string>}>
     */
    public function woredas(StaffUser $user): array
    {
        $translated = DirectoryTable::translatedSql('directory.woredas', 'w', ['name' => 'name']);
        $names = DirectoryTable::namesSql('directory.woredas', 'w', 'name', 'name');

        /** @var list<object{id: string, code: string, name: string, kind: string, active: bool, kebeles: int, active_kebeles: int, current: string, names: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "SELECT w.id, w.code, w.name, w.kind, w.active,
                    (SELECT count(*) FROM directory.kebeles k WHERE k.woreda_id = w.id)::int AS kebeles,
                    (SELECT count(*) FROM directory.kebeles k WHERE k.woreda_id = w.id AND k.active)::int AS active_kebeles,
                    {$translated} AS current, {$names} AS names
               FROM directory.woredas w
              ORDER BY w.active DESC, w.code",
        ));

        return array_map(fn (object $r): array => [
            'id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'kind' => $r->kind, 'active' => $r->active,
            'kebeles' => $r->kebeles, 'active_kebeles' => $r->active_kebeles,
            'translated' => DirectoryTable::translated($r->current, ['name']),
            'names' => DirectoryTable::names($r->names),
        ], $rows);
    }

    /**
     * The kebeles of one woreda, active ones first, then by code.
     *
     * @return list<array{id: string, code: string, name: string, active: bool, translated: array<string, array<string, bool>>, names: array<string, string>}>
     *
     * @throws DirectoryEntryNotFound
     */
    public function kebeles(StaffUser $user, string $woredaId): array
    {
        DirectoryTable::id($woredaId, 'No such woreda.');
        $translated = DirectoryTable::translatedSql('directory.kebeles', 'k', ['name' => 'name']);
        $names = DirectoryTable::namesSql('directory.kebeles', 'k', 'name', 'name');

        /** @var array{0: bool, 1: list<object{id: string, code: string, name: string, active: bool, current: string, names: string}>} $result */
        $result = StaffContext::run($user->id, fn (): array => [
            (bool) DB::scalar('SELECT EXISTS (SELECT 1 FROM directory.woredas WHERE id = ?::uuid)', [$woredaId]),
            DB::select(
                "SELECT k.id, k.code, k.name, k.active, {$translated} AS current, {$names} AS names
                   FROM directory.kebeles k
                  WHERE k.woreda_id = ?::uuid
                  ORDER BY k.active DESC, k.code",
                [$woredaId],
            ),
        ]);
        if (! $result[0]) {
            throw new DirectoryEntryNotFound('No such woreda.');
        }

        return array_map(fn (object $r): array => [
            'id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'active' => $r->active,
            'translated' => DirectoryTable::translated($r->current, ['name']),
            'names' => DirectoryTable::names($r->names),
        ], $result[1]);
    }

    /**
     * @return string the new woreda's id
     *
     * @throws DirectoryChangeRefused|DirectoryCodeTaken|InvalidArgumentException
     */
    public function addWoreda(StaffUser $contentOwner, string $code, string $name, string $kind): string
    {
        return (string) DirectoryTable::write($contentOwner, fn (): mixed => DB::scalar(
            'INSERT INTO directory.woredas (code, name, kind) VALUES (?, ?, ?) RETURNING id',
            [trim($code), trim($name), $kind],
        ), self::REFUSED, 'Another woreda already has this code.', self::invalid());
    }

    /**
     * @param  array<string, string|bool|null>  $changes  some of WOREDA_FIELDS
     *
     * @throws DirectoryChangeRefused|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function changeWoreda(StaffUser $contentOwner, string $woredaId, array $changes): void
    {
        [$sets, $values] = DirectoryTable::changes(self::WOREDA_FIELDS, $changes, $woredaId, 'No such woreda.');
        $updated = DirectoryTable::write($contentOwner, fn (): mixed => DB::update(
            "UPDATE directory.woredas SET {$sets} WHERE id = ?::uuid",
            $values,
        ), self::REFUSED, 'Another woreda already has this code.', self::invalid());

        if ($updated === 0) {
            throw new DirectoryEntryNotFound('No such woreda.');
        }
    }

    /**
     * @return string the new kebele's id
     *
     * @throws DirectoryChangeRefused|DirectoryCodeTaken|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function addKebele(StaffUser $contentOwner, string $woredaId, string $code, string $name): string
    {
        DirectoryTable::id($woredaId, 'No such woreda.');

        return (string) DirectoryTable::write($contentOwner, fn (): mixed => DB::scalar(
            'INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?::uuid, ?, ?) RETURNING id',
            [$woredaId, trim($code), trim($name)],
        ), self::REFUSED, 'Another kebele in this woreda already has this code.', self::invalid());
    }

    /**
     * @param  array<string, string|bool|null>  $changes  some of KEBELE_FIELDS
     *
     * @throws DirectoryChangeRefused|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function changeKebele(StaffUser $contentOwner, string $kebeleId, array $changes): void
    {
        [$sets, $values] = DirectoryTable::changes(self::KEBELE_FIELDS, $changes, $kebeleId, 'No such kebele.');
        $updated = DirectoryTable::write($contentOwner, fn (): mixed => DB::update(
            "UPDATE directory.kebeles SET {$sets} WHERE id = ?::uuid",
            $values,
        ), self::REFUSED, 'Another kebele in this woreda already has this code.', self::invalid());

        if ($updated === 0) {
            throw new DirectoryEntryNotFound('No such kebele.');
        }
    }

    private static function invalid(): string
    {
        return 'A place needs a code of 2 to 16 capitals, digits and hyphens, a name of 2 to 160 characters, '
            .'a kind of '.implode(' or ', self::KINDS).' for a woreda, and a woreda that exists for a kebele.';
    }
}
