<?php

namespace App\Actions\Cases;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * A case's category, in words, and each time staff set or changed it
 * (screen C05; issue #1165; Q306), for a case the person can see. The
 * change list is empty for a case they cannot see (RLS on
 * cases.category_changes); the page checks the case itself first.
 */
final class ListCategoryChanges
{
    /**
     * The changes, newest first, with each category's path.
     *
     * @return list<array{from: ?string, to: string, reason: ?string, by: string, role: string, at: string}>
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        /** @var list<object{from_category_id: ?string, to_category_id: string, reason: ?string, by_name: string, changed_role: string, changed_at: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT g.from_category_id, g.to_category_id, g.reason, s.name AS by_name, g.changed_role, g.changed_at
             FROM cases.category_changes g
             JOIN access.staff_users s ON s.id = g.changed_by
             WHERE g.case_id = ?::uuid
             ORDER BY g.changed_at DESC, g.id DESC',
            [$caseId],
        ));
        $names = $rows === [] ? [] : $this->names($user);

        return array_map(fn (object $row): array => [
            'from' => $row->from_category_id === null ? null : ($names[$row->from_category_id] ?? $row->from_category_id),
            'to' => $names[$row->to_category_id] ?? $row->to_category_id,
            'reason' => $row->reason,
            'by' => $row->by_name,
            'role' => $row->changed_role,
            'at' => $row->changed_at,
        ], $rows);
    }

    /**
     * Every category's path, such as "Land › Permits", by id, closed ones
     * too: a case keeps a category that is closed later.
     *
     * @return array<string, string>
     */
    public function names(StaffUser $user): array
    {
        /** @var list<object{id: string, path: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "WITH RECURSIVE tree(id, depth, path) AS (
               SELECT c.id, 1, c.name FROM config.categories c WHERE c.parent_id IS NULL
               UNION ALL
               SELECT c.id, tree.depth + 1, tree.path || ' › ' || c.name
               FROM config.categories c JOIN tree ON c.parent_id = tree.id
               WHERE tree.depth < 10
             )
             SELECT id, path FROM tree ORDER BY path, id",
        ));

        $names = [];
        foreach ($rows as $row) {
            $names[$row->id] = $row->path;
        }

        return $names;
    }
}
