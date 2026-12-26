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

/**
 * What the directory screens (D01, D02, D09) share when a content owner
 * writes a row of the directory schema (issue #86): the role check, the
 * update of named fields, which locales have an approved translation of the
 * current English (issue #100), and the refusals. The table and field names
 * come from the callers' constants, never from the request.
 */
final class DirectoryTable
{
    public const LOCALES = ['har', 'om', 'am'];

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * Runs $callback as the content owner, or refuses.
     *
     * @param  \Closure(): mixed  $callback
     *
     * @throws DirectoryChangeRefused|DirectoryCodeTaken|InvalidArgumentException
     */
    public static function write(StaffUser $contentOwner, \Closure $callback, string $refused, string $taken, string $invalid): mixed
    {
        try {
            $result = StaffContext::run($contentOwner->id, function () use ($callback): mixed {
                if (! (bool) DB::scalar("SELECT directory.staff_acts_as('content_owner')")) {
                    return null;
                }

                return $callback();
            });
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '23505' => new DirectoryCodeTaken($taken, previous: $e),
                '23514', '23502', '23503', '22P02', '22001' => new InvalidArgumentException($invalid, previous: $e),
                default => $e,
            };
        }

        if ($result === null) {
            throw new DirectoryChangeRefused($refused);
        }

        return $result;
    }

    /**
     * The SET list and values for an update of some of $fields; text is
     * trimmed, a number kept as it is, `active` is a boolean.
     *
     * @param  list<string>  $fields
     * @param  array<string, string|int|bool|null>  $changes
     * @return array{0: string, 1: list<string|int|null>}
     *
     * @throws InvalidArgumentException|DirectoryEntryNotFound
     */
    public static function changes(array $fields, array $changes, string $id, string $notFound): array
    {
        $unknown = array_diff(array_keys($changes), $fields);
        if ($changes === [] || $unknown !== []) {
            throw new InvalidArgumentException('Change one or more of: '.implode(', ', $fields).'.');
        }
        self::id($id, $notFound);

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
            if (is_int($value)) {
                $sets[] = "{$field} = ?";
                $values[] = $value;

                continue;
            }
            $sets[] = "{$field} = ?";
            $values[] = $value === null ? null : trim($value);
        }
        $values[] = $id;

        return [implode(', ', $sets), $values];
    }

    /**
     * $id when it is a uuid; anything else names no entry.
     *
     * @throws DirectoryEntryNotFound
     */
    public static function id(string $id, string $notFound): string
    {
        if (preg_match(self::UUID, $id) !== 1) {
            throw new DirectoryEntryNotFound($notFound);
        }

        return $id;
    }

    /**
     * Per locale and field, whether an approved translation of the current
     * English exists. $json is the array that translatedSql() gives.
     *
     * @param  list<string>  $fields
     * @return array<string, array<string, bool>>
     */
    public static function translated(string $json, array $fields): array
    {
        /** @var list<string> $current */
        $current = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $flags = [];
        foreach (self::LOCALES as $locale) {
            foreach ($fields as $field) {
                $flags[$locale][$field] = in_array($locale.':'.$field, $current, true);
            }
        }

        return $flags;
    }

    /**
     * SQL giving the "locale:field" pairs with an approved translation of
     * the current English, as a JSON array, for row alias $alias.
     *
     * @param  array<string, string>  $fields  field → its column on the row
     */
    public static function translatedSql(string $table, string $alias, array $fields): string
    {
        $case = 'CASE t.field';
        foreach ($fields as $field => $column) {
            $case .= " WHEN '{$field}' THEN {$alias}.{$column}";
        }
        $case .= ' END';

        return "coalesce((SELECT jsonb_agg(t.locale || ':' || t.field ORDER BY t.locale, t.field)
                           FROM config.reference_translations t
                          WHERE t.entity_table = '{$table}' AND t.entity_id = {$alias}.id
                            AND t.status = 'approved' AND t.source_text = {$case}), '[]')::text";
    }

    /**
     * A SQL expression for a JSON object of the approved translations of
     * one field of the current English, by locale, such as
     * {"am": "..."} (the D02 names; issue #1237). Read with names().
     */
    public static function namesSql(string $table, string $alias, string $field, string $column): string
    {
        return "coalesce((SELECT jsonb_object_agg(t.locale, t.text ORDER BY t.locale)
                           FROM config.reference_translations t
                          WHERE t.entity_table = '{$table}' AND t.entity_id = {$alias}.id AND t.field = '{$field}'
                            AND t.status = 'approved' AND t.source_text = {$alias}.{$column}), '{}')::text";
    }

    /**
     * The approved translations namesSql() gives, by locale.
     *
     * @return array<string, string>
     */
    public static function names(string $json): array
    {
        $names = [];
        foreach ((array) json_decode($json, true, flags: JSON_THROW_ON_ERROR) as $locale => $text) {
            if (in_array($locale, self::LOCALES, true) && is_string($text)) {
                $names[$locale] = $text;
            }
        }

        return $names;
    }
}
