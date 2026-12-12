<?php

namespace App\Filament\Admin\Pages\Concerns;

use App\Actions\Access\AdminPanelAccess;
use App\Models\StaffUser;
use Filament\Facades\Filament;

/**
 * An admin page only a content owner opens (staff-console-map.md §7:
 * D01–D04 and D07–D09; issue #414).
 */
trait ContentOwnersOnly
{
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(AdminPanelAccess::class)->hasAny($user, ['content_owner']);
    }
}
