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
