<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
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
