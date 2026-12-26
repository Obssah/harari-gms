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
 * data-residency check. The page runs no check and calls nothing. Above
 * the table, tiles for the checks the prototype's D18 shows (issue #1225).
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
     * The checks with a tile, in the prototype's order, and their labels.
     * The prototype's API p95, uptime, SMS gateway and AI node tiles are
     * not here: the system measures none of them.
     *
     * @return array<string, string> check name => tile label
     */
    public static function tileChecks(): array
    {
        return [
            'database' => __('Database'),
            'queue_backlog' => __('Job queue'),
            'failed_jobs' => __('Failed jobs'),
            'scheduler' => __('Scheduler'),
            'malware_scanner' => __('Malware scanner'),
            'wal_archiving' => __('Backups (WAL archiving)'),
            'storage' => __('Storage'),
            'disk' => __('Disk'),
        ];
    }

    /**
     * The tiles: each check of tileChecks() with its status and summary,
     * and how many of all the checks are OK.
     *
     * @param  list<array{name: string, status: string, summary: string}>  $checks
     * @return array{tiles: list<array{label: string, status: string, summary: string, color: string}>, ok: int, all: int}
     */
    public static function tiles(array $checks): array
    {
        $byName = array_column($checks, null, 'name');
        $tiles = [];
        foreach (self::tileChecks() as $name => $label) {
            $check = $byName[$name] ?? ['status' => 'not_run', 'summary' => ''];
            $tiles[] = [
                'label' => $label,
                'status' => $check['status'],
                'summary' => $check['summary'] !== '' ? $check['summary'] : self::statusName($check['status']),
                'color' => self::statusColor($check['status']),
            ];
        }

        return [
            'tiles' => $tiles,
            'ok' => count(array_filter($checks, fn (array $c): bool => $c['status'] === 'ok')),
            'all' => count($checks),
        ];
    }

    /** The badge colour of a check's status, as the table shows it. */
    public static function statusColor(string $status): string
    {
        return match ($status) {
            'ok' => 'success',
            'warning' => 'warning',
            'failed', 'crashed' => 'danger',
            default => 'gray',
        };
    }

    /** A check's status in words, for a tile with no summary. */
    private static function statusName(string $status): string
    {
        return match ($status) {
            'ok' => __('OK'),
            'warning' => __('Warning'),
            'failed' => __('Failed'),
            'crashed' => __('The check crashed'),
            'skipped' => __('Skipped'),
            default => __('Not run yet'),
        };
    }

    /**
     * @return array{checked_at: ?string, checks: list<array{name: string, status: string, summary: string}>, outbound: list<array{purpose: string, host: string, port: ?int, route: string, listed: ?bool}>}
     */
    public function health(): array
    {
        return app(ShowSystemHealth::class)->handle(StepUpCode::user());
    }
}
