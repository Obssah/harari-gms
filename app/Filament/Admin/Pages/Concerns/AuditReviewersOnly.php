<?php

namespace App\Filament\Admin\Pages\Concerns;

use App\Actions\Access\AdminPanelAccess;
use App\Models\StaffUser;
use Filament\Facades\Filament;

/**
 * An admin page only an auditor or the DPO opens (domain-model.md §7;
 * staff-console-map.md §5, D17; issue #412).
 */
trait AuditReviewersOnly
{
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(AdminPanelAccess::class)->hasAny($user, ['auditor', 'dpo']);
    }
}
