<?php

namespace App\Actions\Intake;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * The categories a desk filing may take, for the C14 page (#570; Q98):
 * those the citizen site offers, as config.category_filing_problem decides
 * (the category and every one above it are active, and it has no active
 * child), each named by its path, with the published questionnaire
 * version it asks, if any (Q95, Q97). Names and questions are in English:
 * the staff site is.
 */
final class DeskCategories
{
    /**
     * @return array<string, array{name: string, version_id: ?string, fields: list<array<string, mixed>>}> by category id, in path order
     *
     * @throws JsonException
     */
    public function for(StaffUser $clerk): array
    {
        /** @var list<object{id: string, path: string, version_id: ?string, schema: ?string}> $rows */
        $rows = StaffContext::run($clerk->id, fn (): array => DB::select(
            "WITH RECURSIVE tree(id, depth, path) AS (
               SELECT c.id, 1, c.name FROM config.categories c WHERE c.parent_id IS NULL AND c.active
               UNION ALL
               SELECT c.id, tree.depth + 1, tree.path || ' › ' || c.name
               FROM config.categories c JOIN tree ON c.parent_id = tree.id
               WHERE c.active AND tree.depth < 10
             )
             SELECT t.id, t.path, v.id AS version_id, v.schema::text AS schema
             FROM tree t
             JOIN config.categories c ON c.id = t.id
             LEFT JOIN config.questionnaire_versions v ON v.questionnaire_id = c.questionnaire_id AND v.status = 'published'
             WHERE NOT EXISTS (SELECT 1 FROM config.categories k WHERE k.parent_id = t.id AND k.active)
             ORDER BY t.path, t.id",
        ));

        $categories = [];
        foreach ($rows as $row) {
            $fields = [];
            if ($row->schema !== null) {
                /** @var array{fields?: list<array<string, mixed>>} $schema */
                $schema = json_decode($row->schema, true, 32, JSON_THROW_ON_ERROR);
                $fields = $schema['fields'] ?? [];
            }
            $categories[$row->id] = ['name' => $row->path, 'version_id' => $row->version_id, 'fields' => $fields];
        }

        return $categories;
    }

    /** @return array<string, string> every active office by id, as "CODE · name", for an "office" question */
    public function offices(StaffUser $clerk): array
    {
        /** @var list<object{id: string, code: string, name: string}> $rows */
        $rows = StaffContext::run($clerk->id, fn (): array => DB::select(
            'SELECT o.id, o.code, o.name FROM directory.offices o WHERE o.active ORDER BY o.code',
        ));

        $offices = [];
        foreach ($rows as $row) {
            $offices[$row->id] = "{$row->code} · {$row->name}";
        }

        return $offices;
    }

    /**
     * The officials listed for filers at one office (A09; ADR-0035; issue
     * #952), the most senior first, as "Name · position title": the same
     * test as intake.listed_official, so the desk offers what the
     * citizen site offers and the filing accepts.
     *
     * @return array<string, string> by official id
     */
    public function listedOfficials(StaffUser $clerk, string $officeId): array
    {
        /** @var list<object{id: string, display_name: string, title: string}> $rows */
        $rows = StaffContext::run($clerk->id, fn (): array => DB::select(
            'SELECT o.id, o.display_name, pos.title FROM directory.officials o
             JOIN directory.positions pos ON pos.id = o.position_id
             JOIN directory.units u ON u.id = pos.unit_id
             JOIN directory.offices f ON f.id = u.office_id
             WHERE f.id = ?::uuid AND o.active AND o.shown_to_citizens AND pos.active AND u.active AND f.active
             ORDER BY pos.rank DESC, o.display_name, o.id',
            [$officeId],
        ));

        $officials = [];
        foreach ($rows as $row) {
            $officials[$row->id] = "{$row->display_name} · {$row->title}";
        }

        return $officials;
    }
}
