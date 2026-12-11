<?php

namespace App\Actions\Analytics;

use App\Domain\Analytics\DashboardRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The executive dashboard (C17; issue #246; Q91), for the President's
 * Office viewer (the whole region) and an office head (their offices).
 *
 * One cell per month and group: the region, each office, each woreda or
 * each channel. A count is null when it is hidden (under 5, or hidden so
 * that another cannot be worked out); a rate is null when it is over
 * fewer than 5 cases. Group keys are office and woreda ids or channel
 * codes; the page names them from the directory.
 */
final class ShowExecutiveDashboard
{
    /** The smallest count shown, and the fewest cases a rate is shown over. */
    public const K = 5;

    public const GROUPINGS = ['region', 'office', 'woreda', 'channel'];

    public const MAX_MONTHS = 24;

    /**
     * @param  string  $from  a date in the first month (Y-m-d)
     * @param  string  $to  a date in the last month (Y-m-d)
     * @return array{built_at: ?string, cells: list<array{month: string, group: string, filed: ?int, still_open: ?int, at_l3: ?int, on_time_rate: ?float, median_days: ?float, appeal_rate: ?float, mean_rating: ?float}>}
     *
     * @throws DashboardRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $from, string $to, string $by): array
    {
        try {
            /** @var list<object{month: string, group_key: string, filed: ?int, still_open: ?int, at_l3: ?int, on_time_rate: ?string, median_days: ?string, appeal_rate: ?string, mean_rating: ?string, built_at: ?string}> $rows */
            $rows = StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT month, group_key, filed, still_open, at_l3, on_time_rate, median_days, appeal_rate, mean_rating, built_at
                 FROM analytics.dashboard(?::date, ?::date, ?)',
                [$from, $to, $by],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '42501' => new DashboardRefused('Only the President\'s Office viewer or an office head reads the dashboard.', previous: $e),
                '22023', '22007', '22008' => new InvalidArgumentException('The dashboard needs 1 to '.self::MAX_MONTHS.' months and one of: '.implode(', ', self::GROUPINGS).'.', previous: $e),
                default => $e,
            };
        }

        $rate = static fn (?string $value): ?float => $value === null ? null : (float) $value;
        $cells = [];
        foreach ($rows as $row) {
            $cells[] = [
                'month' => $row->month,
                'group' => $row->group_key,
                'filed' => $row->filed,
                'still_open' => $row->still_open,
                'at_l3' => $row->at_l3,
                'on_time_rate' => $rate($row->on_time_rate),
                'median_days' => $rate($row->median_days),
                'appeal_rate' => $rate($row->appeal_rate),
                'mean_rating' => $rate($row->mean_rating),
            ];
        }

        return ['built_at' => $rows === [] ? null : $rows[0]->built_at, 'cells' => $cells];
    }
}
