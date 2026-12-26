<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Analytics\ShowOfficeScorecards;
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
 * Office scorecards (screen C18; issue #554), over ShowOfficeScorecards
 * (#311; Q116). For the President's Office viewer (every office) and an
 * office head (their offices): per office over 1 to 12 months, the cases
 * filed and still open, the on-time rate, mean rating, appeal rate and
 * overturn rate, with the C17 rules for small numbers, and the office's
 * corrective actions. Read only, and not audited (aggregates only).
 *
 * As the prototype's C18 (issue #1216; staff-console-map.md §32): one card
 * per office above the table, for the same months, with the counts, the
 * rates as bars and the corrective actions done; a hidden figure stays
 * text, with no bar. No letter grades.
 */
final class OfficeScorecardsPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    /** Who reads the scorecards (analytics.office_scorecards). */
    public const ROLES = ['president_office_viewer', 'office_head'];

    /** How many months the page shows unless asked otherwise. */
    public const DEFAULT_MONTHS = 3;

    protected string $view = 'filament.pages.office-scorecards';

    protected static ?string $slug = 'office-scorecards';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Oversight';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office';

    protected static ?int $navigationSort = 9;

    /** When the figures were last rebuilt, Addis Ababa time; null before the first build. */
    #[Locked]
    public ?string $builtAt = null;

    /** Why the scorecards show nothing, when the choice cannot be used. */
    #[Locked]
    public ?string $problem = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, self::ROLES);
    }

    public static function getNavigationLabel(): string
    {
        return __('Office scorecards');
    }

    public function getTitle(): string
    {
        return __('Office scorecards');
    }

    /** The first month offered by default (Y-m-d): DEFAULT_MONTHS back, this month included. */
    public static function defaultFrom(): string
    {
        return (string) array_key_last(array_slice(ExecutiveDashboardPage::months(), 0, self::DEFAULT_MONTHS));
    }

    /**
     * The offices for the months in $filters, keyed by office id, ready to
     * show.
     *
     * @param  array<string, mixed>|null  $filters
     * @return array<string, array<string, mixed>>
     */
    public function offices(?array $filters): array
    {
        $this->problem = null;
        $choice = is_array($filters['show'] ?? null) ? $filters['show'] : [];
        $pick = fn (string $key, string $default): string => is_string($choice[$key] ?? null) && $choice[$key] !== '' ? $choice[$key] : $default;
        $from = $pick('from', self::defaultFrom());
        $to = $pick('to', (string) array_key_first(ExecutiveDashboardPage::months()));

        try {
            $scorecards = app(ShowOfficeScorecards::class)->handle($this->user(), $from, $to);
        } catch (InvalidArgumentException) {
            $this->problem = __('Choose a first month no later than the last, at most :months months apart.', ['months' => ShowOfficeScorecards::MAX_MONTHS]);

            return [];
        } catch (DashboardRefused $e) {
            $this->problem = $e->getMessage();

            return [];
        }

        $this->builtAt = $scorecards['built_at'] === null
            ? null
            : CarbonImmutable::parse($scorecards['built_at'])->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i');

        $rows = [];
        foreach ($scorecards['offices'] as $office) {
            $actions = $office['actions'];
            $rows[$office['office_id']] = $office + [
                'name' => $office['office_active'] ? $office['office_name'] : __(':name (no longer active)', ['name' => $office['office_name']]),
                'on_time' => ExecutiveDashboardPage::percent($office['on_time_rate']),
                'appeals' => ExecutiveDashboardPage::percent($office['appeal_rate']),
                'overturned' => ExecutiveDashboardPage::percent($office['overturn_rate']),
                'rating' => $office['mean_rating'] === null ? null : number_format($office['mean_rating'], 1).' / 5',
                'actions_open' => $actions['open'],
                'actions_overdue' => $actions['overdue'],
                'actions_done' => $actions['done_late'] === 0 ? (string) $actions['done'] : __(':done (:late late)', ['done' => $actions['done'], 'late' => $actions['done_late']]),
                'actions_dropped' => $actions['dropped'],
            ];
        }

        return $rows;
    }

    /**
     * One card per office for the months in $filters (issue #1216), as the
     * prototype's C18 without its letter grades: the counts, the rates as
     * bars, and the corrective actions done of those done and still open.
     * A hidden count, or a rate over too few cases, is text with no bar.
     *
     * @param  array<string, mixed>|null  $filters
     * @return list<array{name: string, filed: string, still_open: string, bars: list<array{label: string, value: string, meter: ?array{value: float, min: int, max: int, low: float, high: float, optimum: int}}>, actions: string, actions_done: int, actions_all: int}>
     */
    public function cards(?array $filters): array
    {
        $cards = [];
        foreach ($this->offices($filters) as $office) {
            $actions = is_array($office['actions'] ?? null) ? $office['actions'] : [];
            $done = is_int($actions['done'] ?? null) ? $actions['done'] : 0;
            $open = is_int($actions['open'] ?? null) ? $actions['open'] : 0;
            $overdue = is_int($actions['overdue'] ?? null) ? $actions['overdue'] : 0;
            $cards[] = [
                'name' => is_string($office['name'] ?? null) ? $office['name'] : '',
                'filed' => is_int($office['filed'] ?? null) ? (string) $office['filed'] : __('Hidden'),
                'still_open' => is_int($office['still_open'] ?? null) ? (string) $office['still_open'] : __('Hidden'),
                'bars' => [
                    self::rateBar(__('On time'), self::rate($office, 'on_time_rate'), true),
                    self::ratingBar(self::rate($office, 'mean_rating')),
                    self::rateBar(__('Appealed'), self::rate($office, 'appeal_rate'), false),
                    self::rateBar(__('Appeals upheld'), self::rate($office, 'overturn_rate'), false),
                ],
                'actions' => __(':done done of :all · :overdue overdue', ['done' => $done, 'all' => $done + $open, 'overdue' => $overdue]),
                'actions_done' => $done,
                'actions_all' => $done + $open,
            ];
        }

        return $cards;
    }

    /**
     * A rate as a bar from 0 to 100%: on time is better high (low mark 70,
     * high 85), appeals better low (low mark 10, high 25).
     *
     * @return array{label: string, value: string, meter: ?array{value: float, min: int, max: int, low: float, high: float, optimum: int}}
     */
    public static function rateBar(string $label, ?float $rate, bool $highIsGood): array
    {
        if ($rate === null) {
            return ['label' => $label, 'value' => __('Too few'), 'meter' => null];
        }

        return [
            'label' => $label,
            'value' => (string) ExecutiveDashboardPage::percent($rate),
            'meter' => [
                'value' => round($rate * 100, 1), 'min' => 0, 'max' => 100,
                'low' => $highIsGood ? 70.0 : 10.0, 'high' => $highIsGood ? 85.0 : 25.0, 'optimum' => $highIsGood ? 100 : 0,
            ],
        ];
    }

    /**
     * The mean rating as a bar from 1 to 5 (low mark 3, high 4).
     *
     * @return array{label: string, value: string, meter: ?array{value: float, min: int, max: int, low: float, high: float, optimum: int}}
     */
    public static function ratingBar(?float $rating): array
    {
        if ($rating === null) {
            return ['label' => __('Mean rating'), 'value' => __('Too few'), 'meter' => null];
        }

        return [
            'label' => __('Mean rating'),
            'value' => number_format($rating, 1).' / 5',
            'meter' => ['value' => round($rating, 1), 'min' => 1, 'max' => 5, 'low' => 3.0, 'high' => 4.0, 'optimum' => 5],
        ];
    }

    /** @param  array<string, mixed>  $office */
    private static function rate(array $office, string $key): ?float
    {
        $rate = $office[$key] ?? null;

        return is_float($rate) || is_int($rate) ? (float) $rate : null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?array $filters): array => $this->offices($filters))
            ->paginated(false)
            ->filters([
                Filter::make('show')
                    ->schema([
                        Select::make('from')->label(__('First month'))->options(fn (): array => ExecutiveDashboardPage::months())
                            ->default(fn (): string => self::defaultFrom())->selectablePlaceholder(false),
                        Select::make('to')->label(__('Last month'))->options(fn (): array => ExecutiveDashboardPage::months())
                            ->default(fn (): string => (string) array_key_first(ExecutiveDashboardPage::months()))->selectablePlaceholder(false),
                    ]),
            ])
            ->columns([
                TextColumn::make('name')->label(__('Office')),
                TextColumn::make('filed')->label(__('Filed'))->placeholder(__('Hidden')),
                TextColumn::make('still_open')->label(__('Still open'))->placeholder(__('Hidden')),
                TextColumn::make('on_time')->label(__('On time'))->placeholder(__('Too few')),
                TextColumn::make('rating')->label(__('Mean rating'))->placeholder(__('Too few')),
                TextColumn::make('appeals')->label(__('Appealed'))->placeholder(__('Too few')),
                TextColumn::make('overturned')->label(__('Appeals upheld'))->placeholder(__('Too few')),
                TextColumn::make('actions_open')->label(__('Corrective actions open')),
                TextColumn::make('actions_overdue')->label(__('Overdue')),
                TextColumn::make('actions_done')->label(__('Done in the period')),
                TextColumn::make('actions_dropped')->label(__('Dropped in the period')),
            ])
            ->emptyStateHeading(fn (): string => $this->problem ?? __('No office to show.'));
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();
        if (! $user instanceof StaffUser) {
            throw new LogicException('The office scorecards need a signed-in staff member.');
        }

        return $user;
    }
}
