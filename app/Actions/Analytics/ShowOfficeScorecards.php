<?php

namespace App\Actions\Analytics;

use App\Domain\Analytics\DashboardRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Office scorecards (C18; issue #311; Q116), for the President's Office
 * viewer (every office) and an office head (their offices).
 *
 * One row per office over 1 to 12 months. The case figures come from the
 * nightly facts and follow the C17 rules (Q91): a count is null when it is
 * hidden, a rate is null when it is over fewer than 5 cases. The overturn
 * rate is the share of appealed cases whose appeal was upheld. The
 * corrective-action counts (C16b) are live: open and overdue now, and done
 * (on time or late) or dropped in the period.
 */
final class ShowOfficeScorecards
{
    public const MAX_MONTHS = 12;

    /**
     * @param  string  $from  a date in the first month (Y-m-d)
     * @param  string  $to  a date in the last month (Y-m-d)
     * @return array{built_at: ?string, offices: list<array{office_id: string, office_name: string, office_active: bool, filed: ?int, still_open: ?int, on_time_rate: ?float, mean_rating: ?float, appeal_rate: ?float, overturn_rate: ?float, actions: array{open: int, overdue: int, done: int, done_late: int, dropped: int}}>}
     *
     * @throws DashboardRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $from, string $to): array
    {
        try {
            /** @var list<object{office_id: string, office_name: string, office_active: bool, filed: ?int, still_open: ?int, on_time_rate: ?string, mean_rating: ?string, appeal_rate: ?string, overturn_rate: ?string, actions_open: int, actions_overdue: int, actions_done: int, actions_done_late: int, actions_dropped: int, built_at: ?string}> $rows */
            $rows = StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT office_id, office_name, office_active, filed, still_open, on_time_rate, mean_rating, appeal_rate, overturn_rate,
                        actions_open, actions_overdue, actions_done, actions_done_late, actions_dropped, built_at
                 FROM analytics.office_scorecards(?::date, ?::date)',
                [$from, $to],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '42501' => new DashboardRefused('Only the President\'s Office viewer or an office head reads the scorecards.', previous: $e),
                '22023', '22007', '22008' => new InvalidArgumentException('The scorecards cover 1 to '.self::MAX_MONTHS.' months.', previous: $e),
                default => $e,
            };
        }

        $rate = static fn (?string $value): ?float => $value === null ? null : (float) $value;
        $offices = [];
        foreach ($rows as $row) {
            $offices[] = [
                'office_id' => $row->office_id,
                'office_name' => $row->office_name,
                'office_active' => $row->office_active,
                'filed' => $row->filed,
                'still_open' => $row->still_open,
                'on_time_rate' => $rate($row->on_time_rate),
                'mean_rating' => $rate($row->mean_rating),
                'appeal_rate' => $rate($row->appeal_rate),
                'overturn_rate' => $rate($row->overturn_rate),
                'actions' => [
                    'open' => $row->actions_open,
                    'overdue' => $row->actions_overdue,
                    'done' => $row->actions_done,
                    'done_late' => $row->actions_done_late,
                    'dropped' => $row->actions_dropped,
                ],
            ];
        }

        return ['built_at' => $rows === [] ? null : $rows[0]->built_at, 'offices' => $offices];
    }
}
