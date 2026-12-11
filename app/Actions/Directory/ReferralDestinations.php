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
 * The referral directory behind screen D09 (issue #289): the places the
 * citizen site offers under "Is this the right place?", and that an early
 * closure refers a citizen to (T4). A content owner adds and changes them;
 * the code never changes. Names and hours are translated through the
 * reference translations (issue #100); the list shows, per locale, whether
 * an approved translation of the current English exists.
 */
final class ReferralDestinations
{
    public const KINDS = ['anti_corruption', 'ombudsman', 'human_rights', 'police', 'court', 'other'];

    public const FIELDS = ['kind', 'name', 'contact', 'hours', 'active'];

    private const REFUSED = 'Only a content owner keeps the referral directory.';

    private const TAKEN = 'Another referral destination already has this code.';

    /**
     * Every destination, active ones first, then by code.
     *
     * @return list<array{id: string, code: string, kind: string, name: string, contact: string, hours: ?string, active: bool, translated: array<string, array<string, bool>>}>
     */
    public function list(StaffUser $user): array
    {
        $translated = DirectoryTable::translatedSql('directory.referral_destinations', 'r', ['name' => 'name', 'hours' => 'hours']);

        /** @var list<object{id: string, code: string, kind: string, name: string, contact: string, hours: ?string, active: bool, current: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "SELECT r.id, r.code, r.kind, r.name, r.contact, r.hours, r.active, {$translated} AS current
               FROM directory.referral_destinations r
              ORDER BY r.active DESC, r.code",
        ));

        return array_map(fn (object $r): array => [
            'id' => $r->id, 'code' => $r->code, 'kind' => $r->kind, 'name' => $r->name, 'contact' => $r->contact,
            'hours' => $r->hours, 'active' => $r->active, 'translated' => DirectoryTable::translated($r->current, ['name', 'hours']),
        ], $rows);
    }

    /**
     * @return string the new destination's id
     *
     * @throws DirectoryChangeRefused|DirectoryCodeTaken|InvalidArgumentException
     */
    public function add(StaffUser $contentOwner, string $code, string $kind, string $name, string $contact, ?string $hours = null): string
    {
        return (string) DirectoryTable::write($contentOwner, fn (): mixed => DB::scalar(
            'INSERT INTO directory.referral_destinations (code, kind, name, contact, hours) VALUES (?, ?, ?, ?, ?) RETURNING id',
            [trim($code), $kind, trim($name), trim($contact), $hours === null ? null : trim($hours)],
        ), self::REFUSED, self::TAKEN, self::invalid());
    }

    /**
     * @param  array<string, string|bool|null>  $changes  some of FIELDS
     *
     * @throws DirectoryChangeRefused|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function change(StaffUser $contentOwner, string $destinationId, array $changes): void
    {
        [$sets, $values] = DirectoryTable::changes(self::FIELDS, $changes, $destinationId, 'No such referral destination.');
        $updated = DirectoryTable::write($contentOwner, fn (): mixed => DB::update(
            "UPDATE directory.referral_destinations SET {$sets} WHERE id = ?::uuid",
            $values,
        ), self::REFUSED, self::TAKEN, self::invalid());

        if ($updated === 0) {
            throw new DirectoryEntryNotFound('No such referral destination.');
        }
    }

    private static function invalid(): string
    {
        return 'A referral destination needs a code of 2 to 16 capitals, digits and hyphens, one of the kinds '
            .implode(', ', self::KINDS).', a name of 2 to 160 characters, a contact of 2 to 500 and hours, if any, of 2 to 200.';
    }
}
