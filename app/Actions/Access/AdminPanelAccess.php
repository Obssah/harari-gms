<?php

namespace App\Actions\Access;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * Who may open the admin panel at /admin and its pages (ADR-0022;
 * staff-console-map.md §5, §7; issues #406, #412): the admin-panel roles
 * in force of an active account, as access.staff_admin_roles() decides.
 * Filament asks at sign-in and at every request, so a role that ends
 * closes the panel or the page at once. The Filament layer may not query
 * the database itself (LayersTest), hence this action.
 */
final class AdminPanelAccess
{
    /**
     * @return list<string> sorted
     */
    public function roles(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{role: string}> $rows */
            $rows = DB::select('SELECT unnest(access.staff_admin_roles()) AS role');

            return array_map(fn (object $row): string => $row->role, $rows);
        });
    }

    /** True when the person has at least one admin-panel role. */
    public function allows(StaffUser $user): bool
    {
        return $this->roles($user) !== [];
    }

    /**
     * True when the person has at least one of $roles.
     *
     * @param  list<string>  $roles
     */
    public function hasAny(StaffUser $user, array $roles): bool
    {
        return array_intersect($this->roles($user), $roles) !== [];
    }
}
