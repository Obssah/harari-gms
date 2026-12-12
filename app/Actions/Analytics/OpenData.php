<?php

namespace App\Actions\Analytics;

use App\Domain\Analytics\OpenDataReleaseNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The open-data releases (screen A28; issue #333; Q127), for the citizen
 * site. The worker freezes each complete month once, as the public
 * statistics gave it that night for the region, each woreda, each
 * top-level category and each channel, with English names and k = 5. A
 * release never changes afterwards, so a file downloaded today says the
 * same next year.
 */
final class OpenData
{
    /** The columns of a release's rows, in the order of the CSV file. */
    public const COLUMNS = ['grouping', 'group', 'name', 'filed', 'closed_rate', 'on_time_rate', 'median_days', 'appeal_rate', 'mean_rating'];

    /**
     * Every release, newest month first.
     *
     * @return list<array{month: string, released_at: string, facts_built_at: string}>
     */
    public function releases(): array
    {
        /** @var list<object{month: string, released_at: string, facts_built_at: string}> $rows */
        $rows = DB::select(
            "SELECT to_char(month, 'YYYY-MM') AS month, released_at, facts_built_at FROM citizen.open_data_releases()",
        );

        return array_map(static fn (object $row): array => [
            'month' => $row->month,
            'released_at' => $row->released_at,
            'facts_built_at' => $row->facts_built_at,
        ], $rows);
    }

    /**
     * One release, by its month (Y-m).
     *
     * @return array{month: string, released_at: string, facts_built_at: string, rows: list<array{grouping: string, group: string, name: ?string, filed: ?int, closed_rate: ?float, on_time_rate: ?float, median_days: ?float, appeal_rate: ?float, mean_rating: ?float}>}
     *
     * @throws OpenDataReleaseNotFound when no release covers the month
     */
    public function release(string $month): array
    {
        if (preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            throw new OpenDataReleaseNotFound('No open-data release covers that month.');
        }

        try {
            /** @var ?object{released_at: string, facts_built_at: string} $release */
            $release = DB::selectOne(
                'SELECT released_at, facts_built_at FROM citizen.open_data_releases() WHERE month = ?::date',
                [$month.'-01'],
            );
            /** @var list<object{breakdown: string, group_key: string, name: ?string, filed: ?int, closed_rate: ?string, on_time_rate: ?string, median_days: ?string, appeal_rate: ?string, mean_rating: ?string}> $rows */
            $rows = DB::select('SELECT * FROM citizen.open_data_release(?::date)', [$month.'-01']);
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'P0002' => new OpenDataReleaseNotFound('No open-data release covers that month.', previous: $e),
                default => $e,
            };
        }

        if ($release === null) {
            throw new OpenDataReleaseNotFound('No open-data release covers that month.');
        }

        $number = static fn (?string $value): ?float => $value === null ? null : (float) $value;

        return [
            'month' => $month,
            'released_at' => $release->released_at,
            'facts_built_at' => $release->facts_built_at,
            'rows' => array_map(static fn (object $row): array => [
                'grouping' => $row->breakdown,
                'group' => $row->group_key,
                'name' => $row->name,
                'filed' => $row->filed,
                'closed_rate' => $number($row->closed_rate),
                'on_time_rate' => $number($row->on_time_rate),
                'median_days' => $number($row->median_days),
                'appeal_rate' => $number($row->appeal_rate),
                'mean_rating' => $number($row->mean_rating),
            ], $rows),
        ];
    }

    /**
     * Releases each complete month that has no release yet (the worker,
     * after the nightly facts); returns the releases made.
     */
    public function releaseDue(): int
    {
        return (int) DB::scalar('SELECT analytics.release_open_data()');
    }

    /**
     * The rows of a release as a CSV file (RFC 4180, UTF-8, a header row).
     * A text that a spreadsheet would read as a formula starts with an
     * apostrophe instead.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function csv(array $rows): string
    {
        $cell = static function (mixed $value): string {
            $text = match (true) {
                $value === null => '',
                is_float($value) => rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.'),
                is_scalar($value) => (string) $value,
                default => '',
            };

            return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
        };

        $lines = [self::line(self::COLUMNS)];
        foreach ($rows as $row) {
            $lines[] = self::line(array_map(static fn (string $column): string => $cell($row[$column] ?? null), self::COLUMNS));
        }

        return implode("\r\n", $lines)."\r\n";
    }

    /** @param  list<string>  $cells */
    private static function line(array $cells): string
    {
        return implode(',', array_map(
            static fn (string $text): string => preg_match('/[",\r\n]/', $text) === 1 ? '"'.str_replace('"', '""', $text).'"' : $text,
            $cells,
        ));
    }
}
