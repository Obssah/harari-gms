<?php

namespace App\Filament\Admin\Pages\Concerns;

use App\Actions\Access\AdminPanelAccess;
use App\Models\StaffUser;
use Filament\Facades\Filament;

/**
 * An admin page only administrators open (ADR-0022; staff-console-map.md
 * §5), checked per page as well as for the panel: the panel also serves
 * auditors, the DPO, translators and content owners (issue #412).
 */
trait AdministratorsOnly
{
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(AdminPanelAccess::class)->hasAny($user, ['administrator']);
    }
}
