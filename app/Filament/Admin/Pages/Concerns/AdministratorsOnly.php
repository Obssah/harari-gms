<?php

namespace App\Filament\Admin\Pages\Concerns;

use App\Actions\Access\AdminPanelAccess;
use App\Models\StaffUser;
use Filament\Facades\Filament;

/**
 * An admin page only administrators open (ADR-0022), checked per page as
 * well as for the panel.
 */
trait AdministratorsOnly
{
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(AdminPanelAccess::class)->allows($user);
    }
}
