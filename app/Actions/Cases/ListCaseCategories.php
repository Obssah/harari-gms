<?php

namespace App\Actions\Cases;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The category of each of a list of cases, by its path ("Land › Permits"),
 * for the lists of the staff console (screen C02's "Needs action today";
 * issue #1205). Read in the person's RLS context: cases.cases' staff_read
 * policy gives only cases they may see, so another case is left out. A
 * case with no category yet maps to null.
 */
final class ListCaseCategories
{
    public function __construct(private readonly ListCategoryChanges $categories) {}

    /**
     * @param  list<string>  $caseIds
     * @return array<string, ?string> case id => category path, or null
     */
    public function handle(StaffUser $user, array $caseIds): array
    {
        $caseIds = array_values(array_unique(array_filter($caseIds, fn (string $id): bool => preg_match('/^[0-9a-f-]{36}$/', $id) === 1)));
        if ($caseIds === []) {
            return [];
        }

        /** @var list<object{id: string, category_id: ?string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT c.id::text AS id, c.category_id::text AS category_id FROM cases.cases c
             WHERE c.id = ANY(?::uuid[]) AND c.tombstoned_at IS NULL',
            ['{'.implode(',', $caseIds).'}'],
        ));

        $names = $rows === [] ? [] : $this->categories->names($user);
        $categories = [];
        foreach ($rows as $row) {
            $categories[$row->id] = $row->category_id === null ? null : ($names[$row->category_id] ?? null);
        }

        return $categories;
    }
}
