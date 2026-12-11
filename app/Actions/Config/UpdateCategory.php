<?php

namespace App\Actions\Config;

use App\Domain\Config\CategoryChangeRefused;
use App\Domain\Config\CategoryNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A content owner changes a category (D03; issue #254; Q94): its name,
 * place in the tree, default routing office, default sensitivity, order or
 * whether it is active, and the questionnaire it asks (D04; issue #256). The
 * key never changes. A renamed category's
 * translations are shown again only once checked against the new English.
 */
final class UpdateCategory
{
    public const FIELDS = ['parent_id', 'name', 'routing_office_id', 'default_sensitivity', 'sort_order', 'active', 'questionnaire_id'];

    /**
     * @param  array<string, string|int|bool|null>  $changes  some of FIELDS
     *
     * @throws CategoryChangeRefused|CategoryNotFound|InvalidArgumentException
     */
    public function handle(StaffUser $contentOwner, string $categoryId, array $changes): void
    {
        $unknown = array_diff(array_keys($changes), self::FIELDS);
        if ($changes === [] || $unknown !== []) {
            throw new InvalidArgumentException('Change one or more of: '.implode(', ', self::FIELDS).'.');
        }
        if (isset($changes['name']) && is_string($changes['name'])) {
            $changes['name'] = trim($changes['name']);
        }

        $sets = [];
        $values = [];
        foreach ($changes as $field => $value) {
            $sets[] = match ($field) {
                'parent_id', 'routing_office_id', 'questionnaire_id' => "{$field} = ?::uuid",
                'active' => "{$field} = ?::boolean",
                default => "{$field} = ?",
            };
            $values[] = is_bool($value) ? ($value ? 'true' : 'false') : $value;
        }
        $values[] = $categoryId;

        try {
            $updated = StaffContext::run($contentOwner->id, function () use ($sets, $values): ?int {
                if (! (bool) DB::scalar("SELECT directory.staff_acts_as('content_owner')")) {
                    return null;
                }

                return DB::update('UPDATE config.categories SET '.implode(', ', $sets).' WHERE id = ?::uuid', $values);
            });
        } catch (QueryException $e) {
            throw CategoryErrors::map($e);
        }

        if ($updated === null) {
            throw new CategoryChangeRefused('Only a content owner adds or changes categories.');
        }
        if ($updated === 0) {
            throw new CategoryNotFound('No such category.');
        }
    }
}
