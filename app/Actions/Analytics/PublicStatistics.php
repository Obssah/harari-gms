<?php

namespace App\Actions\Analytics;

use App\Actions\Directory\CitizenDirectory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The public statistics (screen A28; issue #329; Q125), for the citizen
 * site: counts and shares by complete month and group, from the
 * de-identified case facts. The rules are in citizen.public_statistics:
 * a count under 5 is null, and so is the smallest other count when only
 * one in a month is hidden; a share is null unless at least 5 cases have
 * the attribute and 5 do not; the median and the mean need 5 cases.
 */
final class PublicStatistics
{
    /** The smallest count shown, and the fewest cases on each side of a share. */
    public const K = 5;

    public const GROUPINGS = ['region', 'woreda', 'category', 'channel'];

    public const MAX_MONTHS = 24;

    /**
     * @param  ?string  $from  the first month (Y-m), or null for 11 months before the last
     * @param  ?string  $to  the last month (Y-m), or null for the last complete one
     * @return array{built_at: ?string, rows: list<array{month: string, group: string, name: ?string, name_lang: ?string, filed: ?int, closed_rate: ?float, on_time_rate: ?float, median_days: ?float, appeal_rate: ?float, mean_rating: ?float}>}
     *
     * @throws InvalidArgumentException for a grouping or months the statistics do not cover
     */
    public function handle(?string $from, ?string $to, string $by, string $locale): array
    {
        try {
            /** @var list<object{month: string, group_key: string, name: ?string, name_lang: ?string, filed: ?int, closed_rate: ?string, on_time_rate: ?string, median_days: ?string, appeal_rate: ?string, mean_rating: ?string, built_at: string}> $rows */
            $rows = DB::select(
                "SELECT to_char(month, 'YYYY-MM') AS month, group_key, name, name_lang, filed, closed_rate, on_time_rate,
                        median_days, appeal_rate, mean_rating, built_at
                   FROM citizen.public_statistics(?::date, ?::date, ?, ?::text[])",
                [self::firstDay($from), self::firstDay($to), $by, CitizenDirectory::chain($locale)],
            );
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '22023' => new InvalidArgumentException('The statistics cover 1 to '.self::MAX_MONTHS.' complete months, by one of: '.implode(', ', self::GROUPINGS).'.', previous: $e),
                default => $e,
            };
        }

        $number = static fn (?string $value): ?float => $value === null ? null : (float) $value;

        return [
            'built_at' => $rows === [] ? null : $rows[0]->built_at,
            'rows' => array_map(static fn (object $row): array => [
                'month' => $row->month,
                'group' => $row->group_key,
                'name' => $row->name,
                'name_lang' => $row->name_lang,
                'filed' => $row->filed,
                'closed_rate' => $number($row->closed_rate),
                'on_time_rate' => $number($row->on_time_rate),
                'median_days' => $number($row->median_days),
                'appeal_rate' => $number($row->appeal_rate),
                'mean_rating' => $number($row->mean_rating),
            ], $rows),
        ];
    }

    private static function firstDay(?string $month): ?string
    {
        return $month === null ? null : $month.'-01';
    }
}
