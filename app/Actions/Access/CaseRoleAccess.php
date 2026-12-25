<?php

namespace App\Actions\Access;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * Whether the signed-in person holds one of some case roles in force on an
 * active account, as sla.staff_acts_as() decides, for the staff panel's
 * pages (issue #452). Filament asks at every request, so a role that ends
 * closes the page at once. The Filament layer may not query the database
 * itself (LayersTest), hence this action.
 */
final class CaseRoleAccess
{
    /**
     * True when the person holds at least one of $roles.
     *
     * @param  non-empty-list<string>  $roles
     */
    public function actsAs(StaffUser $user, array $roles): bool
    {
        return StaffContext::run($user->id, fn (): bool => DB::scalar(
            'SELECT sla.staff_acts_as(?::text[]) IS NOT NULL',
            ['{'.implode(',', $roles).'}'],
        ) === true);
    }

    /**
     * Which of $roles the person holds in force, in the order given, read
     * in one query, for the home page's sections (issue #1155).
     *
     * @param  list<string>  $roles
     * @return list<string>
     */
    public function held(StaffUser $user, array $roles): array
    {
        if ($roles === []) {
            return [];
        }

        return StaffContext::run($user->id, function () use ($roles): array {
            /** @var list<object{role: string}> $rows */
            $rows = DB::select(
                'SELECT r.role FROM unnest(?::text[]) WITH ORDINALITY AS r(role, n) WHERE sla.staff_acts_as(ARRAY[r.role]) IS NOT NULL ORDER BY r.n',
                ['{'.implode(',', $roles).'}'],
            );

            return array_map(fn (object $row): string => $row->role, $rows);
        });
    }
}
