<?php

namespace App\Actions\Analytics;

use App\Domain\Analytics\DashboardRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * "Repeat-issue offices" on the executive dashboard (screen C17; issue
 * #1215), over analytics.repeat_issue_offices: each office with at least 5
 * cases filed in the period whose current root cause is the same, with
 * that root cause and the count, the most first. Fewer than 5 gives no
 * row. For the President's Office viewer (every office) and an office head
 * (their offices).
 */
final class ListRepeatIssueOffices
{
    /**
     * @param  string  $from  a date in the first month (Y-m-d)
     * @param  string  $to  a date in the last month (Y-m-d)
     * @return list<array{office_id: string, office_name: string, root_cause_code: string, root_cause_label: string, cases: int}>
     *
     * @throws DashboardRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $from, string $to): array
    {
        try {
            /** @var list<object{office_id: string, office_name: string, root_cause_code: string, root_cause_label: string, cases: int}> $rows */
            $rows = StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT office_id, office_name, root_cause_code, root_cause_label, cases FROM analytics.repeat_issue_offices(?::date, ?::date)',
                [$from, $to],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '42501' => new DashboardRefused('Only the President\'s Office viewer or an office head reads the dashboard.', previous: $e),
                '22023', '22007', '22008' => new InvalidArgumentException('A period is 1 to '.ShowDashboardPeriod::MAX_MONTHS.' months.', previous: $e),
                default => $e,
            };
        }

        return array_map(fn (object $row): array => [
            'office_id' => $row->office_id,
            'office_name' => $row->office_name,
            'root_cause_code' => $row->root_cause_code,
            'root_cause_label' => $row->root_cause_label,
            'cases' => $row->cases,
        ], $rows);
    }
}
