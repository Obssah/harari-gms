<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Analytics\PublicStatistics;
use App\Actions\Citizen\CitizenFlags;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Letters\LetterComposer;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * /{locale}/statistics (screen A28; issue #858; Q244): the public
 * statistics of #329 (Q125) as a table. For the region, the last 12
 * complete months, newest first; by woreda, category or channel, one
 * month (`?month=`, by default the last complete one), a row per group.
 * A count under 5, and a share or average over too few cases, is hidden
 * by the database and shown as a dash with a note.
 */
final class StatisticsPage
{
    public const MONTHS = 12;

    public function __invoke(Request $request, PublicStatistics $statistics, LetterComposer $composer, CitizenFlags $flags): Response
    {
        // Shown only while the D13 flag public.statistics is on (Q93; issue #965).
        abort_unless($flags->on(CitizenFlags::STATISTICS), 404);

        $locale = app()->getLocale();
        $by = $request->query('by');
        $by = is_string($by) && in_array($by, PublicStatistics::GROUPINGS, true) ? $by : 'region';
        $months = self::months();
        $month = $request->query('month');
        $month = is_string($month) && in_array($month, $months, true) ? $month : null;

        $invalid = false;
        try {
            $found = $by === 'region' || $month === null
                ? $statistics->handle($by === 'region' ? null : $months[0], $by === 'region' ? null : $months[0], $by, $locale)
                : $statistics->handle($month, $month, $by, $locale);
        } catch (InvalidArgumentException) {
            $invalid = true;
            $found = ['built_at' => null, 'rows' => []];
        }

        $rows = $found['rows'];
        if ($by === 'region') {
            usort($rows, fn (array $a, array $b): int => strcmp($b['month'], $a['month']));
        }

        return response()->view('citizen.statistics', [
            'by' => $by,
            'groupings' => PublicStatistics::GROUPINGS,
            'month' => $month ?? $months[0],
            'monthLabel' => self::label($month ?? $months[0]),
            'months' => array_map(fn (string $value): array => ['value' => $value, 'label' => self::label($value)], $months),
            'rows' => array_map(fn (array $row): array => self::shown($row, $by), $rows),
            'k' => PublicStatistics::K,
            'built' => $found['built_at'] === null ? null : $composer->day(
                CarbonImmutable::parse($found['built_at'])->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d'),
                $locale,
            ),
            'invalid' => $invalid,
        ], $invalid ? 422 : 200);
    }

    /**
     * The last complete months in Addis Ababa, newest first, as Y-m.
     *
     * @return list<string>
     */
    public static function months(): array
    {
        $first = CarbonImmutable::now(EthiopianCalendar::timezone())->startOfMonth();

        return array_map(fn (int $back): string => $first->subMonthsNoOverflow($back)->format('Y-m'), range(1, self::MONTHS));
    }

    /** A month (Y-m) as the page names it; the statistics count by Gregorian month. */
    public static function label(string $month): string
    {
        [$year, $number] = array_map(intval(...), explode('-', $month));

        return self::text('stats.month', ['month' => self::text('common.month.gc.'.$number), 'year' => (string) $year]);
    }

    /**
     * A fixed text in the page's language. A key that names a group of
     * texts is a mistake in the page, not something to show.
     *
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        $text = __($key, $replace);
        if (! is_string($text)) {
            throw new InvalidArgumentException("The statistics text {$key} is not a single text.");
        }

        return $text;
    }

    /**
     * @param  array{month: string, group: string, name: ?string, name_lang: ?string, filed: ?int, closed_rate: ?float, on_time_rate: ?float, median_days: ?float, appeal_rate: ?float, mean_rating: ?float}  $row
     * @return array{label: string, lang: string, cells: array<string, ?string>}
     */
    private static function shown(array $row, string $by): array
    {
        $percent = fn (?float $rate): ?string => $rate === null ? null : self::text('stats.percent', ['n' => (string) (int) round($rate * 100)]);

        $locale = app()->getLocale();
        [$label, $lang] = match (true) {
            $by === 'region' => [self::label($row['month']), $locale],
            $by === 'channel' => [self::text('stats.channel.'.$row['group']), $locale],
            $row['name'] === null => [self::text('stats.group.none'), $locale],
            default => [$row['name'], $row['name_lang'] ?? $locale],
        };

        return [
            'label' => $label,
            'lang' => $lang,
            'cells' => [
                'filed' => $row['filed'] === null ? null : (string) $row['filed'],
                'closed' => $percent($row['closed_rate']),
                'on_time' => $percent($row['on_time_rate']),
                'median_days' => $row['median_days'] === null ? null : self::text('stats.days', ['n' => rtrim(rtrim(number_format($row['median_days'], 1, '.', ''), '0'), '.')]),
                'appealed' => $percent($row['appeal_rate']),
                'rating' => $row['mean_rating'] === null ? null : self::text('stats.rating', ['n' => number_format($row['mean_rating'], 1, '.', '')]),
            ],
        ];
    }
}
