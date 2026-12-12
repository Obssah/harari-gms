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
}
