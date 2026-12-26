<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Analytics\ListRepeatIssueOffices;
use App\Actions\Analytics\ShowDashboardPeriod;
use App\Actions\Analytics\ShowExecutiveDashboard;
use App\Actions\Directory\Geography;
use App\Actions\Directory\OrgDirectory;
use App\Domain\Analytics\DashboardRefused;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use LogicException;
use UnitEnum;

/**
 * The executive dashboard (screen C17; issue #550), over
 * ShowExecutiveDashboard (#246; Q91). For the President's Office viewer
 * (the region) and an office head (their offices): per month and group,
 * the cases filed, still open and open at L3, and the on-time rate,
 * median days to close, appeal rate and mean rating. Counts under 5 come
 * back hidden, and rates over fewer than 5 cases too; the page says so
 * and never works them out. Read only, and not audited (aggregates only).
 *
 * As the prototype's C17 (issue #1215; staff-console-map.md §31), above
 * the table, which stays: period buttons (this month, the last 3 or the
 * last 12 months, each against the months before); four tiles, received,
 * still open, on time, and satisfaction with the appeal rate, each with
 * its change; the monthly volume of the last 12 months and the on-time
 * rate by office as bars; the cases per woreda as counts; and the offices
 * with at least 5 cases of one root cause. The figures come from
 * analytics.dashboard_period and analytics.repeat_issue_offices, which hide
 * what the monthly dashboard hides; a hidden figure has no change. No
 * figure per 1,000 residents: there are no population figures.
 */
final class ExecutiveDashboardPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    /** Who reads the dashboard (analytics.dashboard). */
    public const ROLES = ['president_office_viewer', 'office_head'];

    /** How many months back the month lists go. */
    public const MONTHS_OFFERED = 60;

    protected string $view = 'filament.pages.executive-dashboard';

    protected static ?string $slug = 'executive-dashboard';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Oversight';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 8;

    /** When the figures were last rebuilt, Addis Ababa time; null before the first build. */
    #[Locked]
    public ?string $builtAt = null;

    /** Why the dashboard shows nothing, when the choice cannot be used. */
    #[Locked]
    public ?string $problem = null;

    /** The period of the tiles and bars (issue #1215): month, quarter or year; set by choosePeriod only. */
    #[Locked]
    public string $period = 'quarter';

    /** How many months each period covers, this month included. */
    public const PERIOD_MONTHS = ['month' => 1, 'quarter' => 3, 'year' => 12];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, self::ROLES);
    }

    public static function getNavigationLabel(): string
    {
        return __('Executive dashboard');
    }

    public function getTitle(): string
    {
        return __('Executive dashboard');
    }

    /** @return array<string, string> period => its button */
    public static function periods(): array
    {
        return ['month' => __('Month'), 'quarter' => __('Quarter'), 'year' => __('Year')];
    }

    /** Shows the tiles and bars for another period; another name is not read. */
    public function choosePeriod(string $period): void
    {
        if (array_key_exists($period, self::PERIOD_MONTHS)) {
            $this->period = $period;
        }
    }

    /**
     * The first days of the period's first and last months, and of the
     * months before it, as long (Y-m-d).
     *
     * @return array{first: string, last: string, before_first: string, before_last: string}
     */
    public static function span(string $period, CarbonImmutable $today): array
    {
        $months = self::PERIOD_MONTHS[$period] ?? self::PERIOD_MONTHS['quarter'];
        $last = $today->startOfMonth();
        $first = $last->subMonths($months - 1);
        $beforeLast = $first->subMonth();

        return [
            'first' => $first->format('Y-m-d'),
            'last' => $last->format('Y-m-d'),
            'before_first' => $beforeLast->subMonths($months - 1)->format('Y-m-d'),
            'before_last' => $beforeLast->format('Y-m-d'),
        ];
    }

    /**
     * Everything above the table for the chosen period, ready to show;
     * null when the person cannot read the dashboard.
     *
     * @return array{months: string, before: string, tiles: list<array{label: string, value: string, change: ?string, tone: string, note: ?string}>, volume: list<array{month: string, filed: ?int, share: int, in_period: bool}>, on_time: list<array{office: string, percent: int}>, on_time_hidden: int, woredas: list<array{woreda: string, filed: ?int, share: int}>, repeat: list<array{office: string, cause: string, cases: int}>}|null
     */
    public function overview(): ?array
    {
        $user = $this->user();
        $span = self::span($this->period, CarbonImmutable::now(EthiopianCalendar::timezone()));
        $period = app(ShowDashboardPeriod::class);

        try {
            $now = $period->handle($user, $span['first'], $span['last'], 'region')['region'] ?? null;
            $before = $period->handle($user, $span['before_first'], $span['before_last'], 'region')['region'] ?? null;
            $offices = $period->handle($user, $span['first'], $span['last'], 'office');
            $woredas = $period->handle($user, $span['first'], $span['last'], 'woreda');
            $yearStart = CarbonImmutable::parse($span['last'])->subMonths(11)->format('Y-m-d');
            $monthly = app(ShowExecutiveDashboard::class)->handle($user, $yearStart, $span['last'], 'region')['cells'];
            $repeat = app(ListRepeatIssueOffices::class)->handle($user, $span['first'], $span['last']);
        } catch (DashboardRefused|InvalidArgumentException) {
            return null;
        }

        $empty = ['filed' => null, 'still_open' => null, 'on_time_rate' => null, 'appeal_rate' => null, 'mean_rating' => null];
        $now ??= $empty;
        $before ??= $empty;

        return [
            'months' => self::monthRange($span['first'], $span['last']),
            'before' => self::monthRange($span['before_first'], $span['before_last']),
            'tiles' => self::tiles($now, $before),
            'volume' => self::volume($monthly, $span['first']),
            'on_time' => self::onTimeBars($offices, $this->groupNames('office')),
            'on_time_hidden' => count(array_filter($offices, fn (array $office): bool => $office['on_time_rate'] === null)),
            'woredas' => self::woredaCounts($woredas, $this->groupNames('woreda')),
            'repeat' => array_map(fn (array $row): array => [
                'office' => $row['office_name'], 'cause' => $row['root_cause_label'], 'cases' => $row['cases'],
            ], $repeat),
        ];
    }

    /** "October 2026" or "October – December 2026" or across years. */
    public static function monthRange(string $first, string $last): string
    {
        $from = CarbonImmutable::parse($first);
        $to = CarbonImmutable::parse($last);

        return match (true) {
            $first === $last => $from->format('F Y'),
            $from->year === $to->year => $from->format('F').' – '.$to->format('F Y'),
            default => $from->format('F Y').' – '.$to->format('F Y'),
        };
    }

    /**
     * The four tiles: each figure of the period, or "Hidden"/"Too few", and
     * its change against the months before when both are shown.
     *
     * @param  array{filed: ?int, still_open: ?int, on_time_rate: ?float, appeal_rate: ?float, mean_rating: ?float}  $now
     * @param  array{filed: ?int, still_open: ?int, on_time_rate: ?float, appeal_rate: ?float, mean_rating: ?float}  $before
     * @return list<array{label: string, value: string, change: ?string, tone: string, note: ?string}>
     */
    public static function tiles(array $now, array $before): array
    {
        $received = self::trend($now['filed'], $before['filed'], 'percent', null);
        $open = self::trend($now['still_open'], $before['still_open'], 'count', false);
        $onTime = self::trend($now['on_time_rate'], $before['on_time_rate'], 'points', true);
        $rating = self::trend($now['mean_rating'], $before['mean_rating'], 'rating', true);
        $appeals = self::trend($now['appeal_rate'], $before['appeal_rate'], 'points', false);

        return [
            ['label' => __('Received'), 'value' => $now['filed'] === null ? __('Hidden') : (string) $now['filed'], 'change' => $received['text'], 'tone' => $received['tone'], 'note' => null],
            ['label' => __('Still open'), 'value' => $now['still_open'] === null ? __('Hidden') : (string) $now['still_open'], 'change' => $open['text'], 'tone' => $open['tone'], 'note' => __('of the cases filed in these months')],
            ['label' => __('On time'), 'value' => self::percent($now['on_time_rate']) ?? __('Too few'), 'change' => $onTime['text'], 'tone' => $onTime['tone'], 'note' => null],
            [
                'label' => __('Satisfaction'),
                'value' => $now['mean_rating'] === null ? __('Too few') : number_format($now['mean_rating'], 1).' / 5',
                'change' => $rating['text'],
                'tone' => $rating['tone'],
                'note' => $now['appeal_rate'] === null
                    ? __('Appeal rate: too few')
                    : __('Appeal rate: :rate', ['rate' => self::percent($now['appeal_rate'])]).($appeals['text'] === null ? '' : ' ('.$appeals['text'].')'),
            ],
        ];
    }

    /**
     * The change of a figure against the months before: a percentage of a
     * count, a difference of a count, points of a rate or of a rating.
     * None when either is hidden, or for a percentage when there were none
     * before. $upIsGood says whether a rise is good news (null: neither).
     *
     * @return array{text: ?string, tone: string}
     */
    public static function trend(int|float|null $now, int|float|null $before, string $how, ?bool $upIsGood): array
    {
        if ($now === null || $before === null || ($how === 'percent' && (float) $before === 0.0)) {
            return ['text' => null, 'tone' => 'flat'];
        }

        $delta = match ($how) {
            'percent' => (int) round(($now - $before) / $before * 100),
            'points' => (int) round(($now - $before) * 100),
            'rating' => round($now - $before, 1),
            default => (int) round($now - $before),
        };
        if ((float) $delta === 0.0) {
            return ['text' => __('Same as the months before'), 'tone' => 'flat'];
        }

        $size = match ($how) {
            'percent' => abs($delta).'%',
            'points' => trans_choice(':count point|:count points', abs((int) $delta)),
            'rating' => number_format(abs($delta), 1),
            default => (string) abs($delta),
        };
        $up = $delta > 0;

        return [
            'text' => ($up ? '▲ ' : '▼ ').__(':size on the months before', ['size' => $size]),
            'tone' => $upIsGood === null ? 'flat' : ($up === $upIsGood ? 'good' : 'bad'),
        ];
    }

    /**
     * The monthly volume bars: each month's cases filed (null when hidden),
     * as a share of the busiest month, and whether it is in the period.
     *
     * @param  list<array{month: string, group: string, filed: ?int}>  $cells
     * @return list<array{month: string, filed: ?int, share: int, in_period: bool}>
     */
    public static function volume(array $cells, string $first): array
    {
        $max = max([1, ...array_map(fn (array $cell): int => $cell['filed'] ?? 0, $cells)]);

        return array_map(fn (array $cell): array => [
            'month' => CarbonImmutable::parse($cell['month'])->format('F Y'),
            'filed' => $cell['filed'],
            'share' => $cell['filed'] === null ? 0 : intdiv($cell['filed'] * 100, $max),
            'in_period' => $cell['month'] >= $first,
        ], $cells);
    }

    /**
     * The on-time rate of each office whose rate is shown, lowest first.
     *
     * @param  array<string, array{on_time_rate: ?float}>  $offices
     * @param  array<string, string>  $names
     * @return list<array{office: string, percent: int}>
     */
    public static function onTimeBars(array $offices, array $names): array
    {
        $bars = [];
        foreach ($offices as $id => $office) {
            if ($office['on_time_rate'] !== null) {
                $bars[] = ['office' => $names[$id] ?? (string) $id, 'percent' => (int) round($office['on_time_rate'] * 100)];
            }
        }
        usort($bars, fn (array $a, array $b): int => [$a['percent'], $a['office']] <=> [$b['percent'], $b['office']]);

        return $bars;
    }

    /**
     * The cases filed in each woreda in the period, the most first, hidden
     * ones last, with each count as a share of the largest.
     *
     * @param  array<string, array{filed: ?int}>  $woredas
     * @param  array<string, string>  $names
     * @return list<array{woreda: string, filed: ?int, share: int}>
     */
    public static function woredaCounts(array $woredas, array $names): array
    {
        $max = max([1, ...array_map(fn (array $woreda): int => $woreda['filed'] ?? 0, array_values($woredas))]);
        $rows = [];
        foreach ($woredas as $id => $woreda) {
            $filed = $woreda['filed'];
            $rows[] = ['woreda' => $names[$id] ?? (string) $id, 'filed' => $filed, 'share' => $filed === null ? 0 : intdiv($filed * 100, $max)];
        }
        usort($rows, fn (array $a, array $b): int => [$a['filed'] === null, -($a['filed'] ?? 0), $a['woreda']] <=> [$b['filed'] === null, -($b['filed'] ?? 0), $b['woreda']]);

        return $rows;
    }

    /** @return array<string, string> how the rows are grouped */
    public static function groupings(): array
    {
        return [
            'region' => __('The whole region'),
            'office' => __('Each office'),
            'woreda' => __('Each woreda'),
            'channel' => __('Each channel'),
        ];
    }

    /** @return array<string, string> channel code => name */
    public static function channels(): array
    {
        return [
            'web' => __('Website'),
            'app' => __('Mobile app'),
            'sms' => __('SMS'),
            'telegram' => __('Telegram'),
            'assisted' => __('Assisted at a desk'),
            'paper' => __('Paper form'),
        ];
    }

    /**
     * The months offered, newest first: the first day of each month
     * (Y-m-d) => its name, Addis Ababa time.
     *
     * @return array<string, string>
     */
    public static function months(): array
    {
        $month = CarbonImmutable::now(EthiopianCalendar::timezone())->startOfMonth();
        $months = [];
        for ($i = 0; $i < self::MONTHS_OFFERED; $i++) {
            $months[$month->format('Y-m-d')] = $month->format('F Y');
            $month = $month->subMonth();
        }

        return $months;
    }

    /**
     * The cells for the choice in $filters, keyed by month and group,
     * ready to show.
     *
     * @param  array<string, mixed>|null  $filters
     * @return array<string, array<string, mixed>>
     */
    public function cells(?array $filters): array
    {
        $this->problem = null;
        $choice = is_array($filters['show'] ?? null) ? $filters['show'] : [];
        $months = self::months();
        $pick = fn (string $key, string $default): string => is_string($choice[$key] ?? null) && $choice[$key] !== '' ? $choice[$key] : $default;
        $from = $pick('from', (string) array_key_last(array_slice($months, 0, 12)));
        $to = $pick('to', (string) array_key_first($months));
        $by = $pick('by', 'region');

        try {
            $dashboard = app(ShowExecutiveDashboard::class)->handle($this->user(), $from, $to, $by);
        } catch (InvalidArgumentException) {
            $this->problem = __('Choose a first month no later than the last, at most :months months apart, and a grouping.', ['months' => ShowExecutiveDashboard::MAX_MONTHS]);

            return [];
        } catch (DashboardRefused $e) {
            $this->problem = $e->getMessage();

            return [];
        }

        $this->builtAt = $dashboard['built_at'] === null
            ? null
            : CarbonImmutable::parse($dashboard['built_at'])->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i');
        $names = $this->groupNames($by);

        $rows = [];
        foreach ($dashboard['cells'] as $cell) {
            $rows[$cell['month'].'|'.$cell['group']] = $cell + [
                'month_name' => CarbonImmutable::parse($cell['month'])->format('F Y'),
                'group_name' => $names[$cell['group']] ?? $cell['group'],
                'on_time' => self::percent($cell['on_time_rate']),
                'appeals' => self::percent($cell['appeal_rate']),
                'median' => $cell['median_days'] === null ? null : number_format($cell['median_days'], 1),
                'rating' => $cell['mean_rating'] === null ? null : number_format($cell['mean_rating'], 1).' / 5',
            ];
        }

        return $rows;
    }

    /** A rate from 0 to 1 as a whole percentage; null stays null. */
    public static function percent(?float $rate): ?string
    {
        return $rate === null ? null : round($rate * 100).'%';
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?array $filters): array => $this->cells($filters))
            ->paginated(false)
            ->filters([
                Filter::make('show')
                    ->schema([
                        Select::make('from')->label(__('First month'))->options(fn (): array => self::months())
                            ->default(fn (): string => (string) array_key_last(array_slice(self::months(), 0, 12)))->selectablePlaceholder(false),
                        Select::make('to')->label(__('Last month'))->options(fn (): array => self::months())
                            ->default(fn (): string => (string) array_key_first(self::months()))->selectablePlaceholder(false),
                        Select::make('by')->label(__('Group by'))->options(self::groupings())->default('region')->selectablePlaceholder(false),
                    ]),
            ])
            ->columns([
                TextColumn::make('month_name')->label(__('Month')),
                TextColumn::make('group_name')->label(__('Group')),
                TextColumn::make('filed')->label(__('Filed'))->placeholder(__('Hidden')),
                TextColumn::make('still_open')->label(__('Still open'))->placeholder(__('Hidden')),
                TextColumn::make('at_l3')->label(__('Open at L3'))->placeholder(__('Hidden')),
                TextColumn::make('on_time')->label(__('On time'))->placeholder(__('Too few')),
                TextColumn::make('median')->label(__('Median days to close'))->placeholder(__('Too few')),
                TextColumn::make('appeals')->label(__('Appealed'))->placeholder(__('Too few')),
                TextColumn::make('rating')->label(__('Mean rating'))->placeholder(__('Too few')),
            ])
            ->emptyStateHeading(fn (): string => $this->problem ?? __('No figures for these months.'));
    }

    /**
     * The names of the groups: offices and woredas from the directory,
     * channels by name, the region as such.
     *
     * @return array<string, string>
     */
    private function groupNames(string $by): array
    {
        return match ($by) {
            'office' => array_column(app(OrgDirectory::class)->tree($this->user()), 'name', 'id'),
            'woreda' => array_column(app(Geography::class)->woredas($this->user()), 'name', 'id'),
            'channel' => self::channels(),
            default => ['region' => __('The whole region')],
        };
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();
        if (! $user instanceof StaffUser) {
            throw new LogicException('The executive dashboard needs a signed-in staff member.');
        }

        return $user;
    }
}
