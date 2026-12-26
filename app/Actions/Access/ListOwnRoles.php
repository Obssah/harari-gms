<?php

namespace App\Actions\Access;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The roles the signed-in person holds in force, with the office or the
 * language each is for, for the console's top bar (issue #1175). "In
 * force" as sla.staff_acts_as has it: an active account and an assignment
 * whose period includes now. Oldest first, so the first is the role the
 * person has held longest.
 */
final class ListOwnRoles
{
    /**
     * @return list<array{role: string, scope: string, office: ?string, locale: ?string}>
     */
    public function handle(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{role: string, scope: string, office: ?string, locale: ?string}> $rows */
            $rows = DB::select(
                "SELECT a.role, a.scope_kind AS scope, o.name AS office, a.scope_locale AS locale
                 FROM access.role_assignments a
                 JOIN access.staff_users s ON s.id = a.staff_user_id
                 LEFT JOIN directory.offices o ON a.scope_kind = 'office' AND o.id = a.scope_id
                 WHERE a.staff_user_id = access.current_staff_id()
                   AND s.status = 'active'
                   AND now() <@ tstzrange(a.valid_from, a.valid_to)
                 ORDER BY a.valid_from, a.role",
            );

            return array_map(fn (object $row): array => [
                'role' => $row->role,
                'scope' => $row->scope,
                'office' => $row->office,
                'locale' => $row->locale,
            ], $rows);
        });
    }
}
