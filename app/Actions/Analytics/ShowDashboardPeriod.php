<?php

namespace App\Actions\Analytics;

use App\Domain\Analytics\DashboardRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The executive dashboard over a period (screen C17; issue #1215; Q91),
 * over analytics.dashboard_period, for the same people as the monthly
 * dashboard: per group (the region, each office, each woreda or each
 * channel), the cases filed and still open and the on-time rate, appeal
 * rate and mean rating, over 1 to 12 whole months. A figure is null when
 * it is hidden: under 5, over fewer than 5 cases, hidden in one of its
 * months, or hidden so that another cannot be worked out.
 */
final class ShowDashboardPeriod
{
    public const MAX_MONTHS = 12;

    /**
     * @param  string  $from  a date in the first month (Y-m-d)
     * @param  string  $to  a date in the last month (Y-m-d)
     * @return array<string, array{filed: ?int, still_open: ?int, on_time_rate: ?float, appeal_rate: ?float, mean_rating: ?float}> group => its figures
     *
     * @throws DashboardRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $from, string $to, string $by): array
    {
        try {
            /** @var list<object{group_key: string, filed: ?int, still_open: ?int, on_time_rate: ?string, appeal_rate: ?string, mean_rating: ?string}> $rows */
            $rows = StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT group_key, filed, still_open, on_time_rate, appeal_rate, mean_rating FROM analytics.dashboard_period(?::date, ?::date, ?)',
                [$from, $to, $by],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '42501' => new DashboardRefused('Only the President\'s Office viewer or an office head reads the dashboard.', previous: $e),
                '22023', '22007', '22008' => new InvalidArgumentException('A period is 1 to '.self::MAX_MONTHS.' months, grouped by one of: '.implode(', ', ShowExecutiveDashboard::GROUPINGS).'.', previous: $e),
                default => $e,
            };
        }

        $rate = static fn (?string $value): ?float => $value === null ? null : (float) $value;
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row->group_key] = [
                'filed' => $row->filed,
                'still_open' => $row->still_open,
                'on_time_rate' => $rate($row->on_time_rate),
                'appeal_rate' => $rate($row->appeal_rate),
                'mean_rating' => $rate($row->mean_rating),
            ];
        }

        return $groups;
    }
}
