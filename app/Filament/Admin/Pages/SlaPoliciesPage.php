<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Config\ListCategories;
use App\Actions\Sla\SlaPolicies;
use App\Domain\Sla\SlaPolicyRefused;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ReasonField;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The policies part of D05 and D06 (staff-console-map.md §5; sla-
 * escalation.md §2, §5; Q105, Q107; issue #418), over SlaPolicies (#285).
 * A version never changes: publishing makes a new one, for cases
 * registered from then on, with a reason and a fresh authenticator code.
 * The database checks each number's range.
 */
final class SlaPoliciesPage extends Page implements HasTable
{
    use AdministratorsOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [SlaPolicyRefused::class];

    protected string $view = 'filament.admin.pages.sla-policies';

    protected static ?string $slug = 'sla-policies';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Case configuration';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    public static function getNavigationLabel(): string
    {
        return __('SLA policies');
    }

    public function getTitle(): string
    {
        return __('SLA policies');
    }

    /** @return array<string, string> each number's label, in the order SlaPolicies::NUMBERS gives */
    public static function numberLabels(): array
    {
        return [
            'ack_paper_working_days' => __('Acknowledge a paper filing (working days)'),
            'first_response_working_days' => __('First response (working days)'),
            'resolution_days' => __('Resolution (days)'),
            'extension_max_days' => __('Longest extension (days)'),
            'extension_max_count' => __('Most extensions'),
            'at_risk_pct' => __('At risk at (% of the resolution time)'),
            'half_time_pct' => __('L0 reminder at (% of the resolution time)'),
            'late_days' => __('L3 when breached by more than (days)'),
            'hold_overdue_working_days' => __('L1 when a hold review is overdue by (working days)'),
            'no_action_working_days' => __('L2 when L1 has no staff action for (working days)'),
            'transfer_cap' => __('Most transfers'),
            'no_reply_days_with_channel' => __('Close for no reply, citizen has a channel (days)'),
            'no_reply_days_without_channel' => __('Close for no reply, no channel (days)'),
            'appeal_days' => __('Appeal window (days)'),
            'rating_window_days' => __('Rating window (days)'),
            'reopen_days' => __('Reopen window (days)'),
        ];
    }

    /**
     * Keyed by policy id: the region default first.
     *
     * @return array<string, array{policy_id: string, category_id: ?string, category_key: ?string, priority: string, version_id: string, version: int, numbers: array<string, int>, published_by_name: ?string, published_at: string, reason: ?string}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(SlaPolicies::class)->list(StepUpCode::user()) as $policy) {
            $rows[$policy['policy_id']] = $policy;
        }

        return $rows;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addCategoryPolicy')
                ->label(__('Add a category policy'))
                ->icon('heroicon-o-plus')
                ->modalDescription(__('Its numbers start from what applies to the category now; change them afterwards with Publish new version.'))
                ->schema([
                    Select::make('category_id')->label(__('Category'))->required()->searchable()
                        ->options(fn (): array => $this->categories()),
                    Select::make('priority')->label(__('Priority'))->required()->options(self::priorities()),
                    ReasonField::make(),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, SlaPolicies::STEP_UP_ACTION, null, $data);
                    $this->publish($action, self::text($data, 'category_id'), self::text($data, 'priority') ?? '', [], $data);
                }),
        ];
    }

    /**
     * The region default's first-response and resolution targets, standard
     * and urgent, for the line above the table (D05; issue #1229).
     *
     * @return list<array{priority: string, first_response: int, resolution: int, version: int}>
     */
    public function targets(): array
    {
        $targets = [];
        foreach ($this->rows() as $policy) {
            if ($policy['category_key'] === null && isset($policy['numbers']['first_response_working_days'], $policy['numbers']['resolution_days'])) {
                $targets[] = [
                    'priority' => self::priorities()[$policy['priority']] ?? $policy['priority'],
                    'first_response' => $policy['numbers']['first_response_working_days'],
                    'resolution' => $policy['numbers']['resolution_days'],
                    'version' => $policy['version'],
                ];
            }
        }

        return $targets;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('category_key')->label(__('Covers'))->fontFamily('mono')->placeholder(__('Region default')),
                TextColumn::make('priority')->label(__('Priority'))->badge()
                    ->formatStateUsing(fn (string $state): string => self::priorities()[$state] ?? $state),
                TextColumn::make('version')->label(__('Version')),
                TextColumn::make('numbers.resolution_days')->label(__('Resolution (days)')),
                TextColumn::make('numbers.first_response_working_days')->label(__('First response (working days)')),
                TextColumn::make('numbers.at_risk_pct')->label(__('At risk (%)')),
                TextColumn::make('published_by_name')->label(__('Published by'))->placeholder(__('Seeded default')),
                TextColumn::make('published_at')->label(__('Published at'))->dateTime('Y-m-d H:i', EthiopianCalendar::timezone()),
            ])
            ->recordActions([
                Action::make('versions')
                    ->label(__('Versions'))
                    ->icon('heroicon-o-queue-list')
                    ->color('gray')
                    ->modalHeading(fn (array $record): string => __('Versions of :policy', ['policy' => self::name($record)]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close'))
                    ->modalContent(fn (array $record) => view('filament.admin.pages.sla-policy-versions', [
                        'versions' => app(SlaPolicies::class)->versions(StepUpCode::user(), $record['policy_id']),
                        'labels' => self::numberLabels(),
                    ])),
                Action::make('publish')
                    ->label(__('Publish new version'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->modalHeading(fn (array $record): string => __('New version of :policy', ['policy' => self::name($record)]))
                    ->modalDescription(__('Cases already registered keep the version they started with. The database checks each number\'s range.'))
                    ->fillForm(fn (array $record): array => $record['numbers'])
                    ->schema([
                        Grid::make(2)->schema(self::numberFields()),
                        ReasonField::make(),
                        StepUpCode::field(),
                    ])
                    ->action(function (array $data, array $record, Action $action): void {
                        StepUpCode::grant($action, SlaPolicies::STEP_UP_ACTION, null, $data);
                        $numbers = [];
                        foreach (array_keys(self::numberLabels()) as $key) {
                            $numbers[$key] = is_numeric($data[$key] ?? null) ? (int) $data[$key] : 0;
                        }
                        $this->publish($action, $record['category_id'], $record['priority'], $numbers, $data);
                    }),
            ]);
    }

    /**
     * @param  array<string, int>  $numbers
     * @param  array<string, mixed>  $data
     */
    private function publish(Action $action, ?string $categoryId, string $priority, array $numbers, array $data): void
    {
        ConsoleChange::run($action, fn (): bool => app(SlaPolicies::class)->publish(
            StepUpCode::user(), $categoryId, $priority, $numbers, ReasonField::from($data), StaffAddress::current(),
        ) !== '', self::REFUSALS);
    }

    /** @return array<string, string> active categories, by key */
    private function categories(): array
    {
        $options = [];
        foreach (app(ListCategories::class)->handle(StepUpCode::user()) as $category) {
            if ($category['active']) {
                $options[$category['id']] = $category['key'];
            }
        }
        asort($options);

        return $options;
    }

    /** @return list<TextInput> */
    private static function numberFields(): array
    {
        $fields = [];
        foreach (self::numberLabels() as $key => $label) {
            $fields[] = TextInput::make($key)->label($label)->required()->integer()->minValue(0)->maxValue(365);
        }

        return $fields;
    }

    /** @return array<string, string> */
    private static function priorities(): array
    {
        return ['standard' => __('Standard'), 'urgent' => __('Urgent')];
    }

    /** @param  array<string, mixed>  $record  a row of rows() */
    private static function name(array $record): string
    {
        $priority = self::text($record, 'priority') ?? '';

        return (self::text($record, 'category_key') ?? __('the region default')).' · '.(self::priorities()[$priority] ?? $priority);
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
