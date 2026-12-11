<?php

namespace App\Actions\Config;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The D03 page (issue #254; Q94): every category, active or not, in tree
 * order, with its routing office and, per translated language, whether its
 * name is approved, a draft, stale (approved for an English that has since
 * changed) or missing, so missing translations are flagged.
 */
final class ListCategories
{
    public const LOCALES = ['har', 'om', 'am'];

    /**
     * @return list<array{id: string, key: string, parent_id: ?string, depth: int, name: string, routing_office_id: ?string, routing_office_name: ?string, default_sensitivity: string, sort_order: int, active: bool, questionnaire_id: ?string, translations: array<string, string>}>
     */
    public function handle(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{id: string, key: string, parent_id: ?string, depth: int, name: string, routing_office_id: ?string, routing_office_name: ?string, default_sensitivity: string, sort_order: int, active: bool, questionnaire_id: ?string, har: string, om: string, am: string}> $rows */
            $rows = DB::select(
                "WITH RECURSIVE tree(id, depth, path) AS (
                   SELECT c.id, 1, ARRAY[lpad(c.sort_order::text, 4, '0') || c.key]
                   FROM config.categories c WHERE c.parent_id IS NULL
                   UNION ALL
                   SELECT c.id, tree.depth + 1, tree.path || (lpad(c.sort_order::text, 4, '0') || c.key)
                   FROM config.categories c JOIN tree ON c.parent_id = tree.id
                   WHERE tree.depth < 3
                 )
                 SELECT c.id, c.key, c.parent_id, t.depth, c.name, c.routing_office_id, o.name AS routing_office_name,
                        c.default_sensitivity, c.sort_order, c.active, c.questionnaire_id,
                        config.category_translation_state(c.id, c.name, 'har') AS har,
                        config.category_translation_state(c.id, c.name, 'om') AS om,
                        config.category_translation_state(c.id, c.name, 'am') AS am
                 FROM tree t
                 JOIN config.categories c ON c.id = t.id
                 LEFT JOIN directory.offices o ON o.id = c.routing_office_id
                 ORDER BY t.path",
            );

            $list = [];
            foreach ($rows as $row) {
                $list[] = [
                    'id' => $row->id,
                    'key' => $row->key,
                    'parent_id' => $row->parent_id,
                    'depth' => $row->depth,
                    'name' => $row->name,
                    'routing_office_id' => $row->routing_office_id,
                    'routing_office_name' => $row->routing_office_name,
                    'default_sensitivity' => $row->default_sensitivity,
                    'sort_order' => $row->sort_order,
                    'active' => $row->active,
                    'questionnaire_id' => $row->questionnaire_id,
                    'translations' => ['har' => $row->har, 'om' => $row->om, 'am' => $row->am],
                ];
            }

            return $list;
        });
    }
}
