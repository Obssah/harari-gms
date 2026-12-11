<?php

namespace App\Actions\Directory;

use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Directory\DirectoryCodeTaken;
use App\Domain\Directory\DirectoryEntryNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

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

    public const LOCALES = ['har', 'om', 'am'];

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * Every destination, active ones first, then by code.
     *
     * @return list<array{id: string, code: string, kind: string, name: string, contact: string, hours: ?string, active: bool, translated: array<string, array{name: bool, hours: bool}>}>
     */
    public function list(StaffUser $user): array
    {
        /** @var list<object{id: string, code: string, kind: string, name: string, contact: string, hours: ?string, active: bool, current: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "SELECT r.id, r.code, r.kind, r.name, r.contact, r.hours, r.active,
                    coalesce((SELECT jsonb_agg(t.locale || ':' || t.field ORDER BY t.locale, t.field)
                                FROM config.reference_translations t
                               WHERE t.entity_table = 'directory.referral_destinations' AND t.entity_id = r.id
                                 AND t.status = 'approved'
                                 AND t.source_text = CASE t.field WHEN 'name' THEN r.name ELSE r.hours END), '[]')::text AS current
               FROM directory.referral_destinations r
              ORDER BY r.active DESC, r.code",
        ));

        return array_map(function (object $r): array {
            /** @var list<string> $current */
            $current = json_decode($r->current, true, flags: JSON_THROW_ON_ERROR);
            $translated = [];
            foreach (self::LOCALES as $locale) {
                $translated[$locale] = [
                    'name' => in_array($locale.':name', $current, true),
                    'hours' => $r->hours !== null && in_array($locale.':hours', $current, true),
                ];
            }

            return [
                'id' => $r->id, 'code' => $r->code, 'kind' => $r->kind, 'name' => $r->name, 'contact' => $r->contact,
                'hours' => $r->hours, 'active' => $r->active, 'translated' => $translated,
            ];
        }, $rows);
    }

    /**
     * @return string the new destination's id
     *
     * @throws DirectoryChangeRefused|DirectoryCodeTaken|InvalidArgumentException
     */
    public function add(StaffUser $contentOwner, string $code, string $kind, string $name, string $contact, ?string $hours = null): string
    {
        return (string) $this->write($contentOwner, fn (): mixed => DB::scalar(
            'INSERT INTO directory.referral_destinations (code, kind, name, contact, hours) VALUES (?, ?, ?, ?, ?) RETURNING id',
            [trim($code), $kind, trim($name), trim($contact), $hours === null ? null : trim($hours)],
        ));
    }

    /**
     * @param  array<string, string|bool|null>  $changes  some of FIELDS
     *
     * @throws DirectoryChangeRefused|DirectoryEntryNotFound|InvalidArgumentException
     */
    public function change(StaffUser $contentOwner, string $destinationId, array $changes): void
    {
        $unknown = array_diff(array_keys($changes), self::FIELDS);
        if ($changes === [] || $unknown !== []) {
            throw new InvalidArgumentException('Change one or more of: '.implode(', ', self::FIELDS).'.');
        }
        if (preg_match(self::UUID, $destinationId) !== 1) {
            throw new DirectoryEntryNotFound('No such referral destination.');
        }

        $sets = [];
        $values = [];
        foreach ($changes as $field => $value) {
            if ($field === 'active') {
                if (! is_bool($value)) {
                    throw new InvalidArgumentException('Active is true or false.');
                }
                $sets[] = 'active = ?::boolean';
                $values[] = $value ? 'true' : 'false';

                continue;
            }
            if (is_bool($value)) {
                throw new InvalidArgumentException("The {$field} is text.");
            }
            $sets[] = "{$field} = ?";
            $values[] = $value === null ? null : trim($value);
        }
        $values[] = $destinationId;

        $updated = $this->write($contentOwner, fn (): mixed => DB::update(
            'UPDATE directory.referral_destinations SET '.implode(', ', $sets).' WHERE id = ?::uuid',
            $values,
        ));

        if ($updated === 0) {
            throw new DirectoryEntryNotFound('No such referral destination.');
        }
    }

    /** @param  \Closure(): mixed  $callback */
    private function write(StaffUser $contentOwner, \Closure $callback): mixed
    {
        try {
            $result = StaffContext::run($contentOwner->id, function () use ($callback): mixed {
                if (! (bool) DB::scalar("SELECT directory.staff_acts_as('content_owner')")) {
                    return null;
                }

                return $callback();
            });
        } catch (QueryException $e) {
            throw self::refusal($e);
        }

        if ($result === null) {
            throw new DirectoryChangeRefused('Only a content owner keeps the referral directory.');
        }

        return $result;
    }

    private static function refusal(QueryException $e): Throwable
    {
        return match ($e->getCode()) {
            '42501' => new DirectoryChangeRefused('Only a content owner keeps the referral directory.', previous: $e),
            '23505' => new DirectoryCodeTaken('Another referral destination already has this code.', previous: $e),
            '23514', '23502', '22P02', '22001' => new InvalidArgumentException(
                'A referral destination needs a code of 2 to 16 capitals, digits and hyphens, one of the kinds '
                .implode(', ', self::KINDS).', a name of 2 to 160 characters, a contact of 2 to 500 and hours, if any, of 2 to 200.',
                previous: $e,
            ),
            default => $e,
        };
    }
}
