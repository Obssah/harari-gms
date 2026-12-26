<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Sla\HolidayCalendar;
use App\Domain\Sla\HolidayChangeRefused;
use App\Domain\Sla\HolidayNotFound;
use App\Filament\Admin\Pages\Concerns\ContentOwnersOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Lang;
use UnitEnum;

/**
 * D07 holiday calendar (staff-console-map.md §5; sla-escalation.md §6;
 * issue #414), over HolidayCalendar (#287). One Ethiopian year at a time.
 * A content owner enters, moves and removes holidays; a second content
 * owner confirms, and only confirmed holidays count for the clocks. Dates
 * that have passed are read-only.
 */
final class HolidayCalendarPage extends Page implements HasTable
{
    use ContentOwnersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [HolidayChangeRefused::class, HolidayNotFound::class];

    private const NAME = '/^[a-z][a-z0-9_]*$/';

    private const PREFIX = 'sla.holiday.';

    public int $year;

    protected string $view = 'filament.admin.pages.holiday-calendar';

    protected static ?string $slug = 'holidays';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Case configuration';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 5;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    public static function getNavigationLabel(): string
    {
        return __('Holiday calendar');
    }

    public function getTitle(): string
    {
        return __('Holiday calendar');
    }

    public function mount(): void
    {
        $this->year = app(EthiopianCalendar::class)->toEthiopian(CarbonImmutable::now(EthiopianCalendar::timezone()))->year;
    }

    /**
     * Keyed by holiday id, by date.
     *
     * @return array<string, array{id: string, name_key: string, kind: string, eth_month: ?int, eth_day: ?int, date: string, ethiopian: string, name: ?string, confirmed: bool, entered_by_name: ?string, confirmed_by_name: ?string, editable: bool}>
     */
    public function rows(): array
    {
        $calendar = app(EthiopianCalendar::class);
        $rows = [];
        foreach (app(HolidayCalendar::class)->year(StepUpCode::user(), $this->year) as $holiday) {
            $day = CarbonImmutable::parse($holiday['date'], EthiopianCalendar::timezone());
            // The English name, as in the prototype's D07, once the language file has it (issue #1237).
            $name = Lang::has($holiday['name_key'], 'en', false) ? __($holiday['name_key'], [], 'en') : null;
            $rows[$holiday['id']] = $holiday + [
                'ethiopian' => $calendar->formatEthiopian($day),
                'name' => is_string($name) ? $name : null,
            ];
        }

        return $rows;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('previousYear')
                ->label(__('Previous year'))
                ->icon('heroicon-o-chevron-left')
                ->color('gray')
                ->visible(fn (): bool => $this->year > 2000)
                ->action(fn () => $this->year--),
            Action::make('nextYear')
                ->label(__('Next year'))
                ->icon('heroicon-o-chevron-right')
                ->color('gray')
                ->visible(fn (): bool => $this->year < 2100)
                ->action(fn () => $this->year++),
            Action::make('addFixed')
                ->label(__('Add fixed holiday'))
                ->icon('heroicon-o-plus')
                ->modalDescription(__('A fixed holiday falls on the same Ethiopian month and day every year. A second content owner confirms it before it counts.'))
                ->schema([
                    self::nameField(),
                    Select::make('month')->label(__('Ethiopian month'))->required()
                        ->options(fn (): array => self::months()),
                    TextInput::make('day')->label(__('Day'))->required()->integer()->minValue(1)->maxValue(30),
                ])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(HolidayCalendar::class)->enterFixed(
                    StepUpCode::user(), self::nameKey($data), (int) $data['month'], (int) $data['day'], StaffAddress::current(),
                ) !== '', self::REFUSALS)),
            Action::make('addMovable')
                ->label(__('Add movable holiday'))
                ->icon('heroicon-o-plus')
                ->modalDescription(__('A movable holiday is one date, today or later, such as a feast set by the moon. A second content owner confirms it before it counts.'))
                ->schema([self::nameField(), self::dateField()])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(HolidayCalendar::class)->enterMovable(
                    StepUpCode::user(), self::nameKey($data), self::date($data), StaffAddress::current(),
                ) !== '', self::REFUSALS)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No holidays in this year yet.'))
            ->columns([
                TextColumn::make('name')->label(__('Holiday'))->wrap()->placeholder(__('No English name in the language file yet')),
                TextColumn::make('name_key')->label(__('Name key'))->fontFamily('mono'),
                TextColumn::make('kind')->label(__('Kind'))->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'fixed' ? __('Fixed') : __('Movable')),
                TextColumn::make('ethiopian')->label(__('Ethiopian date')),
                TextColumn::make('date')->label(__('Gregorian date')),
                IconColumn::make('confirmed')->label(__('Confirmed'))->boolean(),
                TextColumn::make('entered_by_name')->label(__('Entered by'))->placeholder('—'),
                TextColumn::make('confirmed_by_name')->label(__('Confirmed by'))->placeholder('—'),
            ])
            ->recordActions([
                Action::make('confirm')
                    ->label(__('Confirm'))
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (array $record): bool => $record['editable'] && ! $record['confirmed'])
                    ->requiresConfirmation()
                    ->modalDescription(__('Confirm only a holiday someone else entered or moved, once you have checked its date.'))
                    ->action(fn (array $record, Action $action) => $this->change($action, fn (HolidayCalendar $c) => $c->confirm(
                        StepUpCode::user(), $record['id'], StaffAddress::current(),
                    ))),
                Action::make('move')
                    ->label(__('Move'))
                    ->icon('heroicon-o-arrows-right-left')
                    ->visible(fn (array $record): bool => $record['editable'] && $record['kind'] === 'movable')
                    ->modalDescription(__('The new date needs a second content owner to confirm it again.'))
                    ->schema([self::dateField()])
                    ->action(fn (array $data, array $record, Action $action) => $this->change($action, fn (HolidayCalendar $c) => $c->move(
                        StepUpCode::user(), $record['id'], self::date($data), StaffAddress::current(),
                    ))),
                Action::make('remove')
                    ->label(__('Remove'))
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (array $record): bool => $record['editable'])
                    ->requiresConfirmation()
                    ->action(fn (array $record, Action $action) => $this->change($action, fn (HolidayCalendar $c) => $c->remove(
                        StepUpCode::user(), $record['id'], StaffAddress::current(),
                    ))),
            ]);
    }

    /** @param  \Closure(HolidayCalendar): void  $change */
    private function change(Action $action, \Closure $change): void
    {
        ConsoleChange::run($action, function () use ($change): bool {
            $change(app(HolidayCalendar::class));

            return true;
        }, self::REFUSALS);
    }

    private static function nameField(): TextInput
    {
        return TextInput::make('name')
            ->label(__('Name key'))
            ->prefix(self::PREFIX)
            ->helperText(__('Lower-case letters, digits and underscores, such as meskel. Each language names it through the translation editor.'))
            ->required()
            ->maxLength(60)
            ->regex(self::NAME);
    }

    private static function dateField(): DatePicker
    {
        return DatePicker::make('date')->label(__('Gregorian date'))->required()->native(false)->format('Y-m-d');
    }

    /** @return array<int, string> */
    private static function months(): array
    {
        $months = [];
        foreach (range(1, 12) as $month) {
            $months[$month] = $month.' · '.__("common.month.ec.{$month}");
        }

        return $months;
    }

    /** @param  array<string, mixed>  $data */
    private static function nameKey(array $data): string
    {
        return self::PREFIX.(is_string($data['name'] ?? null) ? trim($data['name']) : '');
    }

    /** @param  array<string, mixed>  $data */
    private static function date(array $data): string
    {
        return is_string($data['date'] ?? null) ? $data['date'] : '';
    }
}
