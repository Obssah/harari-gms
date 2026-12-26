<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Directory\Geography;
use App\Actions\Directory\OrgDirectory;
use App\Actions\Directory\WalkInPoints;
use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Directory\DirectoryCodeTaken;
use App\Domain\Directory\DirectoryEntryNotFound;
use App\Filament\Admin\Pages\Concerns\ContentOwnersOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * D01 part c, the walk-in locations (staff-console-map.md §5; Q135;
 * issue #432), over WalkInPoints (#350): where a citizen can file in
 * person, as the citizen site lists them on A29. A content owner adds a
 * location (an office, optionally a kebele desk, days and Addis Ababa
 * opening times) and edits its days and times or makes it not active.
 * The office and kebele of a location never change. No free text.
 */
final class WalkInLocationsPage extends Page implements HasTable
{
    use ContentOwnersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [DirectoryChangeRefused::class, DirectoryCodeTaken::class, DirectoryEntryNotFound::class];

    private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/';

    protected string $view = 'filament.admin.pages.walk-in-locations';

    protected static ?string $slug = 'walk-in-locations';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Organisation';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 9;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-map-pin';

    /** @var ?list<array{id: string, label: string, woreda_id: ?string}> the active offices, read once per request */
    private ?array $offices = null;

    public static function getNavigationLabel(): string
    {
        return __('Walk-in locations');
    }

    public function getTitle(): string
    {
        return __('Walk-in locations');
    }

    /**
     * Keyed by id, active ones first, then by office code and kebele code.
     *
     * @return array<string, array{id: string, office_id: string, office_code: string, office_name: string, kebele_id: ?string, kebele_name: ?string, days: list<int>, opens: string, closes: string, active: bool, office: string, day_names: string, hours: string}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(WalkInPoints::class)->list(StepUpCode::user()) as $point) {
            $rows[$point['id']] = $point + [
                'office' => $point['office_code'].' · '.$point['office_name'],
                'day_names' => implode(', ', array_map(fn (int $day): string => self::days()[$day] ?? (string) $day, $point['days'])),
                'hours' => $point['opens'].'–'.$point['closes'],
            ];
        }

        return $rows;
    }

    /** @return array<int, string> 1 (Monday) to 7 (Sunday) */
    public static function days(): array
    {
        return [1 => __('Monday'), 2 => __('Tuesday'), 3 => __('Wednesday'), 4 => __('Thursday'), 5 => __('Friday'), 6 => __('Saturday'), 7 => __('Sunday')];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add')
                ->label(__('Add a walk-in location'))
                ->icon('heroicon-o-plus')
                ->modalDescription(__('The office and kebele never change once saved. Times are in Addis Ababa, on the 24-hour clock.'))
                ->schema([
                    Select::make('office_id')->label(__('Office'))->required()->searchable()
                        ->options(fn (): array => array_column($this->offices(), 'label', 'id'))
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => $set('kebele_id', null)),
                    Select::make('kebele_id')->label(__('Kebele desk (optional)'))
                        ->options(fn (Get $get): array => $this->kebeles($get('office_id')))
                        ->helperText(__('Leave empty for the office itself. An office in a woreda offers that woreda\'s kebeles.')),
                    ...self::fields(),
                ])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(WalkInPoints::class)->add(
                    StepUpCode::user(), self::text($data, 'office_id') ?? '', self::text($data, 'kebele_id'),
                    self::dayList($data), self::text($data, 'opens') ?? '', self::text($data, 'closes') ?? '',
                ) !== '', self::REFUSALS)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No walk-in location yet.'))
            ->columns([
                TextColumn::make('office')->label(__('Office'))->wrap(),
                TextColumn::make('kebele_name')->label(__('Kebele desk'))->placeholder(__('At the office')),
                TextColumn::make('day_names')->label(__('Days'))->wrap(),
                TextColumn::make('hours')->label(__('Hours'))->fontFamily('mono'),
                TextColumn::make('active')->label(__('Shown'))->badge()
                    ->state(fn (array $record): string => ($record['active'] ?? false) ? __('Active') : __('Not active'))
                    ->color(fn (string $state): string => $state === __('Active') ? 'success' : 'gray'),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->fillForm(fn (array $record): array => [
                        'days' => array_map(strval(...), $record['days'] ?? []),
                        'opens' => $record['opens'] ?? null, 'closes' => $record['closes'] ?? null, 'active' => $record['active'] ?? false,
                    ])
                    ->schema([...self::fields(), Toggle::make('active')->label(__('List it on the citizen sites'))])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $changes = [];
                        $days = self::dayList($data);
                        if ($days !== ($record['days'] ?? [])) {
                            $changes['days'] = $days;
                        }
                        foreach (['opens', 'closes'] as $field) {
                            $value = self::text($data, $field) ?? '';
                            if ($value !== ($record[$field] ?? null)) {
                                $changes[$field] = $value;
                            }
                        }
                        $active = ($data['active'] ?? false) === true;
                        if ($active !== ($record['active'] ?? false)) {
                            $changes['active'] = $active;
                        }
                        if ($changes === []) {
                            return false;
                        }
                        app(WalkInPoints::class)->change(StepUpCode::user(), self::text($record, 'id') ?? '', $changes);

                        return true;
                    }, self::REFUSALS)),
            ]);
    }

    /** @return list<CheckboxList|TextInput> the fields an add and an edit share */
    private static function fields(): array
    {
        return [
            CheckboxList::make('days')->label(__('Days open'))->required()->options(self::days())->columns(4),
            TextInput::make('opens')->label(__('Opens'))->required()->regex(self::TIME)->placeholder('08:30'),
            TextInput::make('closes')->label(__('Closes'))->required()->regex(self::TIME)->placeholder('17:30')
                ->helperText(__('After the opening time.')),
        ];
    }

    /** @return list<array{id: string, label: string, woreda_id: ?string}> */
    private function offices(): array
    {
        if ($this->offices === null) {
            $this->offices = [];
            foreach (app(OrgDirectory::class)->tree(StepUpCode::user()) as $office) {
                if ($office['active']) {
                    $this->offices[] = ['id' => $office['id'], 'label' => $office['code'].' · '.$office['name'], 'woreda_id' => $office['woreda_id']];
                }
            }
        }

        return $this->offices;
    }

    /**
     * The active kebeles a desk of $officeId may be at: those of its woreda,
     * or of every active woreda for a regional office.
     *
     * @return array<string, string>
     */
    private function kebeles(mixed $officeId): array
    {
        $office = null;
        foreach ($this->offices() as $candidate) {
            if ($candidate['id'] === $officeId) {
                $office = $candidate;
            }
        }
        if ($office === null) {
            return [];
        }

        $geography = app(Geography::class);
        $options = [];
        foreach ($geography->woredas(StepUpCode::user()) as $woreda) {
            if (! $woreda['active'] || ($office['woreda_id'] !== null && $office['woreda_id'] !== $woreda['id'])) {
                continue;
            }
            foreach ($geography->kebeles(StepUpCode::user(), $woreda['id']) as $kebele) {
                if ($kebele['active']) {
                    $options[$kebele['id']] = $woreda['name'].' / '.$kebele['name'];
                }
            }
        }

        return $options;
    }

    /**
     * The ticked days as sorted whole numbers without repeats.
     *
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    private static function dayList(array $data): array
    {
        $days = array_values(array_unique(array_map(intval(...), is_array($data['days'] ?? null) ? $data['days'] : [])));
        sort($days);

        return $days;
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
