<?php

namespace App\Support\Reports;

use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What a scheduled report's files print (C19; issue #315; Q117, Q118), in
 * the run's language: the title, the scope, the month, when the case
 * figures were built, one row per office and the notes. A hidden number
 * prints as a dash. Every fixed text goes through __() in the run's
 * language, so an untranslated Harari text falls back as the UI does.
 */
final class ReportLayout
{
    /** The snapshot's office columns, in the order printed. */
    public const COLUMNS = [
        'filed' => 'count', 'still_open' => 'count', 'on_time_rate' => 'percent', 'mean_rating' => 'rating',
        'appeal_rate' => 'percent', 'overturn_rate' => 'percent',
        'actions_open' => 'count', 'actions_overdue' => 'count', 'actions_done' => 'count',
        'actions_done_late' => 'count', 'actions_dropped' => 'count',
    ];

    private const LABELS = [
        'filed' => 'report.col.filed', 'still_open' => 'report.col.still_open', 'on_time_rate' => 'report.col.on_time',
        'mean_rating' => 'report.col.rating', 'appeal_rate' => 'report.col.appeals', 'overturn_rate' => 'report.col.overturned',
        'actions_open' => 'report.col.actions_open', 'actions_overdue' => 'report.col.actions_overdue',
        'actions_done' => 'report.col.actions_done', 'actions_done_late' => 'report.col.actions_late',
        'actions_dropped' => 'report.col.actions_dropped',
    ];

    public const HIDDEN = '–';

    public function __construct(private readonly EthiopianCalendar $calendar) {}

    /**
     * @param  array{id: string, office_id: ?string, office_name: ?string, month: string, locale: string, formats: list<string>, built_at: string, body: array<string, mixed>}  $report  a built run (ScheduledReports::open)
     * @return array{locale: string, title: string, scope: string, period: string, facts: ?string, columns: list<string>, rows: list<array{office: string, cells: list<string>}>, notes: list<string>, month: string}
     */
    public function build(array $report): array
    {
        $locale = $report['locale'];
        $first = CarbonImmutable::parse($report['month'], EthiopianCalendar::timezone())->startOfMonth();
        $last = $first->endOfMonth()->startOfDay();
        $built = $report['body']['facts_built_at'] ?? null;

        $columns = [self::text('report.col.office', [], $locale)];
        foreach (self::LABELS as $key) {
            $columns[] = self::text($key, [], $locale);
        }

        $rows = [];
        $offices = $report['body']['offices'] ?? null;
        if (! is_array($offices)) {
            throw new InvalidArgumentException('The report has no offices.');
        }
        foreach ($offices as $office) {
            if (! is_array($office) || ! is_string($office['office_name'] ?? null)) {
                throw new InvalidArgumentException('A report row has no office name.');
            }
            $name = $office['office_name'];
            $cells = [];
            foreach (self::COLUMNS as $column => $kind) {
                $cells[] = self::cell($office[$column] ?? null, $kind);
            }
            $rows[] = [
                'office' => ($office['office_active'] ?? true) === false ? self::text('report.inactive', ['office' => $name], $locale) : $name,
                'cells' => $cells,
            ];
        }

        return [
            'locale' => $locale,
            'month' => $first->format('Y-m'),
            'title' => self::text('report.title', [], $locale),
            'scope' => $report['office_name'] === null
                ? self::text('report.scope_region', [], $locale)
                : self::text('report.scope_office', ['office' => $report['office_name']], $locale),
            'period' => self::text('report.period', [
                'start' => $this->calendar->format($first, $locale),
                'end' => $this->calendar->format($last, $locale),
            ], $locale),
            'facts' => is_string($built)
                ? self::text('report.facts_built', ['date' => $this->calendar->format(CarbonImmutable::parse($built), $locale, withTime: true)], $locale)
                : null,
            'columns' => $columns,
            'rows' => $rows,
            'notes' => [self::text('report.note.hidden', [], $locale), self::text('report.note.counts_only', [], $locale)],
        ];
    }

    private static function cell(mixed $value, string $kind): string
    {
        if ($value === null) {
            return self::HIDDEN;
        }
        if (! is_int($value) && ! is_float($value)) {
            throw new InvalidArgumentException('A report figure is not a number.');
        }

        return match ($kind) {
            'percent' => (string) (int) round($value * 100).'%',
            'rating' => number_format($value, 1, '.', ''),
            default => (string) $value,
        };
    }

    /**
     * A fixed text in the report's language. A key that names a group of
     * texts is a mistake in the report, not something to print.
     *
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace, string $locale): string
    {
        $text = __($key, $replace, $locale);
        if (! is_string($text)) {
            throw new InvalidArgumentException("The report text {$key} is not a single text.");
        }

        return $text;
    }
}
