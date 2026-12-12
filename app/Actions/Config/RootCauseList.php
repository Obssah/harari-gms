<?php

namespace App\Actions\Config;

use App\Domain\Config\RootCauseChangeRefused;
use App\Domain\Config\RootCauseCodeTaken;
use App\Domain\Config\RootCauseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * The root-cause list (staff-console-map.md C16; FM-082; F40; issue #307;
 * Q114). Staff read it; a content owner adds entries, changes their kind
 * and label, and retires or brings them back. A code never changes and an
 * entry is never deleted, so old tags keep their meaning. The audit
 * trigger records each change.
 */
final class RootCauseList
{
    /** Law, regulation, service, staff conduct or other (F40). */
    public const KINDS = ['law', 'regulation', 'service', 'conduct', 'other'];

    public const FIELDS = ['kind', 'label', 'active'];

    /**
     * Active entries first, then by kind in KINDS order, then by label.
     *
     * @return list<array{code: string, kind: string, label: string, active: bool}>
     */
    public function list(StaffUser $user, bool $activeOnly = false): array
    {
        return StaffContext::run($user->id, function () use ($activeOnly): array {
            /** @var list<object{code: string, kind: string, label: string, active: bool}> $rows */
            $rows = DB::select(
                'SELECT r.code, r.kind, r.label, r.active
                 FROM config.root_causes r
                 WHERE r.active OR NOT ?::boolean
                 ORDER BY r.active DESC, array_position(?::text[], r.kind), r.label, r.code',
                [$activeOnly ? 'true' : 'false', '{'.implode(',', self::KINDS).'}'],
            );

            return array_map(fn (object $row): array => [
                'code' => $row->code,
                'kind' => $row->kind,
                'label' => $row->label,
                'active' => $row->active,
            ], $rows);
        });
    }

    /**
     * @throws RootCauseChangeRefused|RootCauseCodeTaken|InvalidArgumentException
     */
    public function add(StaffUser $contentOwner, string $code, string $kind, string $label): void
    {
        try {
            StaffContext::run($contentOwner->id, fn (): bool => DB::insert(
                'INSERT INTO config.root_causes (code, kind, label) VALUES (?, ?, ?)',
                [$code, $kind, trim($label)],
            ));
        } catch (QueryException $e) {
            throw $this->map($e);
        }
    }

    /**
     * @param  array<string, string|bool>  $changes  some of FIELDS
     *
     * @throws RootCauseChangeRefused|RootCauseNotFound|InvalidArgumentException
     */
    public function change(StaffUser $contentOwner, string $code, array $changes): void
    {
        $unknown = array_diff(array_keys($changes), self::FIELDS);
        if ($changes === [] || $unknown !== []) {
            throw new InvalidArgumentException('Change one or more of: '.implode(', ', self::FIELDS).'.');
        }

        $sets = [];
        $values = [];
        foreach ($changes as $field => $value) {
            $sets[] = $field === 'active' ? 'active = ?::boolean' : "{$field} = ?";
            $values[] = match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                $field === 'label' => trim($value),
                default => $value,
            };
        }
        $values[] = $code;

        try {
            $updated = StaffContext::run($contentOwner->id, function () use ($sets, $values): ?int {
                if (! (bool) DB::scalar("SELECT directory.staff_acts_as('content_owner')")) {
                    return null;
                }

                return DB::update('UPDATE config.root_causes SET '.implode(', ', $sets).' WHERE code = ?', $values);
            });
        } catch (QueryException $e) {
            throw $this->map($e);
        }

        if ($updated === null) {
            throw new RootCauseChangeRefused('Only a content owner adds or changes root causes.');
        }
        if ($updated === 0) {
            throw new RootCauseNotFound('No root cause has that code.');
        }
    }

    private function map(QueryException $e): Throwable
    {
        return match ($e->getCode()) {
            '42501' => new RootCauseChangeRefused('Only a content owner adds or changes root causes.', previous: $e),
            '23505' => new RootCauseCodeTaken('Another root cause already has this code.', previous: $e),
            '23514', '23502', '22P02' => new InvalidArgumentException(
                'A root cause needs a code of lowercase letters, digits and underscores starting with a letter, '
                .'one of the kinds '.implode(', ', self::KINDS).', and a label of 3 to 200 characters.',
                previous: $e,
            ),
            default => $e,
        };
    }
}
