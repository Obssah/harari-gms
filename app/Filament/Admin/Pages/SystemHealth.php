<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Health\ShowSystemHealth;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

/**
 * D18 system health (staff-console-map.md §5; Q106; issue #412), for an
 * administrator: the latest stored result of each health check and every
 * network destination the configuration points to, for the
 * data-residency check. The page runs no check and calls nothing.
 */
final class SystemHealth extends Page
{
    use AdministratorsOnly;

    protected string $view = 'filament.admin.pages.system-health';

    protected static ?string $slug = 'system-health';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Platform';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 5;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-heart';

    public static function getNavigationLabel(): string
    {
        return __('System health');
    }

    public function getTitle(): string
    {
        return __('System health');
    }

    /**
     * @return array{checked_at: ?string, checks: list<array{name: string, status: string, summary: string}>, outbound: list<array{purpose: string, host: string, port: ?int, route: string, listed: ?bool}>}
     */
    public function health(): array
    {
        return app(ShowSystemHealth::class)->handle(StepUpCode::user());
    }
}
