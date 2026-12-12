<?php

namespace App\Filament\Admin\Pages\Concerns;

use App\Actions\Access\AdminPanelAccess;
use App\Models\StaffUser;
use Filament\Facades\Filament;

/**
 * An admin page only the Grievance Office head or a named shutdown deputy
 * opens (sla-escalation.md §7; staff-console-map.md §7, D05; issue #416).
 */
trait ShutdownOfficersOnly
{
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(AdminPanelAccess::class)->hasAny($user, ['grievance_office_head', 'shutdown_deputy']);
    }
}
