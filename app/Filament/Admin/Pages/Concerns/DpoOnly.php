<?php

namespace App\Filament\Admin\Pages\Concerns;

use App\Actions\Access\AdminPanelAccess;
use App\Models\StaffUser;
use Filament\Facades\Filament;

/**
 * An admin page only the DPO opens (staff-console-map.md §7: D10; issue
 * #440). D15 is also the administrator's, so it has its own check.
 */
trait DpoOnly
{
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(AdminPanelAccess::class)->hasAny($user, ['dpo']);
    }
}
