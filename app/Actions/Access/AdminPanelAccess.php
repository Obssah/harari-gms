<?php

namespace App\Actions\Access;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * Who may open the admin panel at /admin (ADR-0022; issue #406): an
 * active administrator, as access.staff_administers() decides. Filament
 * asks at sign-in and at every request, so a role that ends closes the
 * panel at once. The Filament layer may not query the database itself
 * (LayersTest), hence this action.
 */
final class AdminPanelAccess
{
    public function allows(StaffUser $user): bool
    {
        return StaffContext::run($user->id, fn (): bool => DB::scalar('SELECT access.staff_administers()') === true);
    }
}
