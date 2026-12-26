<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Directory\DirectoryTable;
use App\Actions\Directory\Geography;
use App\Actions\Directory\OrgDirectory;
use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Directory\DirectoryCodeTaken;
use App\Domain\Directory\DirectoryEntryNotFound;
use App\Filament\Admin\Pages\Concerns\ContentOwnersOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Actions\Action;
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
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * D01, the organisation directory (staff-console-map.md §5; issues #428,
 * #430), over OrgDirectory (#293): the offices; the units of one office;
 * the positions of one unit, with their officials. A content owner adds
 * and edits them; codes never change, a unit stays in its office and a
 * position in its unit. Moving an official or changing a line manager
 * recomputes who may see open cases (#226). Linking an official to a
 * staff account is part c.
 */
final class OrgDirectoryPage extends Page implements HasTable
{
    use ContentOwnersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [DirectoryChangeRefused::class, DirectoryCodeTaken::class, DirectoryEntryNotFound::class];

    protected string $view = 'filament.admin.pages.org-directory';

    protected static ?string $slug = 'org-directory';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Organisation';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    /** The office whose units are listed; null lists the offices. Only openOffice() sets it. */
    #[Locked]
    public ?string $office = null;

    /** The unit of $office whose positions are listed. Only openUnit() sets it. */
    #[Locked]
    public ?string $unit = null;

    /** @var ?list<array<string, mixed>> the tree, read once per request */
    private ?array $tree = null;

    /** The menu's name for it, as in the Gate D prototype; the page keeps its title (issue #1172). */
    public static function getNavigationLabel(): string
    {
        return __('Org directory');
    }

    public function getTitle(): string
    {
        $office = $this->officeNode();
        $unit = $this->unitNode();
        if ($office !== null && $unit !== null) {
            return __('Positions of :unit', ['unit' => $office['code'].' / '.$unit['code'].' · '.$unit['name']]);
        }

        return $office === null ? __('Organisation directory') : __('Units of :office', ['office' => $office['code'].' · '.$office['name']]);
    }

    /**
     * The offices, the chosen office's units, or the chosen unit's positions, keyed by id.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $office = $this->officeNode();
        $unit = $this->unitNode();
        $rows = [];
        if ($unit !== null) {
            $titles = $this->positionTitles(false);
            foreach (self::list($unit['positions']) as $position) {
                $officials = array_map(
                    fn (array $o): string => self::str($o, 'display_name').(($o['active'] ?? false) ? '' : ' ('.__('not active').')')
                        .(self::str($o, 'staff_name') === '' ? '' : ' → '.self::str($o, 'staff_name')),
                    self::list($position['officials']),
                );
                $rows[self::str($position, 'id')] = [
                    'id' => $position['id'], 'code' => $position['code'], 'name' => $position['title'], 'title' => $position['title'],
                    'rank' => $position['rank'], 'parent_position_id' => $position['parent_position_id'], 'active' => $position['active'],
                    'line_manager' => $titles[self::str($position, 'parent_position_id')] ?? null,
                    'officials' => $officials, 'official_rows' => self::list($position['officials']),
                    'translations' => self::translations($position['translated'], 'title'),
                ];
            }

            return $rows;
        }
        if ($office !== null) {
            foreach (self::list($office['units']) as $u) {
                $rows[self::str($u, 'id')] = [
                    'id' => $u['id'], 'code' => $u['code'], 'name' => $u['name'], 'active' => $u['active'],
                    'positions' => count(self::list($u['positions'])), 'translations' => self::translations($u['translated'], 'name'),
                ];
            }

            return $rows;
        }
        foreach ($this->tree() as $o) {
            $units = self::list($o['units']);
            $active = count(array_filter($units, fn (array $u): bool => ($u['active'] ?? false) === true));
            $rows[self::str($o, 'id')] = [
                'id' => $o['id'], 'code' => $o['code'], 'name' => $o['name'], 'active' => $o['active'],
                'woreda' => $o['woreda_name'] ?? __('Regional'),
                'units' => __(':active of :all active', ['active' => $active, 'all' => count($units)]),
                'translations' => self::translations($o['translated'], 'name'),
            ];
        }

        return $rows;
    }

    public function openOffice(?string $officeId): void
    {
        $this->office = $officeId;
        $this->unit = null;
        if ($this->officeNode() === null) {
            $this->office = null;
        }
        $this->resetTable();
    }

    public function openUnit(?string $unitId): void
    {
        $this->unit = $unitId;
        if ($this->unitNode() === null) {
            $this->unit = null;
        }
        $this->resetTable();
    }

    /** A unit picked in the region tree: its office first, then the unit (issue #1237). */
    public function openTreeUnit(string $officeId, string $unitId): void
    {
        $this->openOffice($officeId);
        if ($this->office !== null) {
            $this->openUnit($unitId);
        }
    }

    /**
     * The region as a tree above the table (D01 prototype; issue #1237):
     * each office, active first, with its units and what each holds. The
     * officials counted are the active ones.
     *
     * @return list<array{id: string, label: string, active: bool, place: string, open: bool, units: list<array{id: string, label: string, active: bool, open: bool, positions: int, officials: int, linked: int, shown: int}>}>
     */
    public function regionTree(): array
    {
        $tree = [];
        foreach ($this->tree() as $office) {
            $units = [];
            foreach (self::list($office['units'] ?? []) as $unit) {
                $positions = self::list($unit['positions'] ?? []);
                $officials = [];
                foreach ($positions as $position) {
                    foreach (self::list($position['officials'] ?? []) as $official) {
                        if (($official['active'] ?? false) === true) {
                            $officials[] = $official;
                        }
                    }
                }
                $units[] = [
                    'id' => self::str($unit, 'id'),
                    'label' => self::str($unit, 'code').' · '.self::str($unit, 'name'),
                    'active' => ($unit['active'] ?? false) === true,
                    'open' => $this->unit !== null && self::str($unit, 'id') === $this->unit,
                    'positions' => count($positions),
                    'officials' => count($officials),
                    'linked' => count(array_filter($officials, fn (array $o): bool => self::str($o, 'staff_user_id') !== '')),
                    'shown' => count(array_filter($officials, fn (array $o): bool => ($o['shown_to_citizens'] ?? false) === true)),
                ];
            }
            $tree[] = [
                'id' => self::str($office, 'id'),
                'label' => self::str($office, 'code').' · '.self::str($office, 'name'),
                'active' => ($office['active'] ?? false) === true,
                'place' => self::str($office, 'woreda_name') === '' ? __('Regional') : self::str($office, 'woreda_name'),
                'open' => $this->office !== null && self::str($office, 'id') === $this->office,
                'units' => $units,
            ];
        }

        return $tree;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label(fn (): string => $this->unit !== null ? __('All units') : __('All offices'))
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->visible(fn (): bool => $this->office !== null)
                ->action(fn () => $this->unit !== null ? $this->openUnit(null) : $this->openOffice(null)),
            Action::make('addOffice')
                ->label(__('Add an office'))
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => $this->office === null)
                ->modalDescription(__('The code never changes once it is saved.'))
                ->schema([
                    self::code(), self::name(),
                    Select::make('woreda_id')->label(__('Woreda'))->searchable()->placeholder(__('Regional office'))
                        ->options(fn (): array => $this->woredas()),
                ])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(OrgDirectory::class)->addOffice(
                    StepUpCode::user(), self::text($data, 'code') ?? '', self::text($data, 'name') ?? '', self::text($data, 'woreda_id'),
                ) !== '', self::REFUSALS)),
            Action::make('addUnit')
                ->label(__('Add a unit'))
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => $this->office !== null && $this->unit === null)
                ->modalDescription(__('The code never changes, and the unit stays in this office.'))
                ->schema([self::code(), self::name()])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(OrgDirectory::class)->addUnit(
                    StepUpCode::user(), $this->office ?? '', self::text($data, 'code') ?? '', self::text($data, 'name') ?? '',
                ) !== '', self::REFUSALS)),
            Action::make('addPosition')
                ->label(__('Add a position'))
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => $this->unit !== null)
                ->modalDescription(__('The code never changes, and the position stays in this unit.'))
                ->schema([self::code(), ...$this->positionFields(null)])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(OrgDirectory::class)->addPosition(
                    StepUpCode::user(), $this->unit ?? '', self::text($data, 'code') ?? '', self::text($data, 'title') ?? '',
                    self::rank($data) ?? 0, self::text($data, 'parent_position_id'),
                ) !== '', self::REFUSALS)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(fn (): string => match (true) {
                $this->unit !== null => __('No position in this unit yet.'),
                $this->office !== null => __('No unit in this office yet.'),
                default => __('No office yet.'),
            })
            ->columns([
                TextColumn::make('code')->label(__('Code'))->fontFamily('mono'),
                TextColumn::make('name')->label(fn (): string => $this->unit !== null ? __('Title') : __('Name'))->wrap(),
                TextColumn::make('woreda')->label(__('Woreda'))->visible(fn (): bool => $this->office === null),
                TextColumn::make('units')->label(__('Units'))->visible(fn (): bool => $this->office === null),
                TextColumn::make('positions')->label(__('Positions'))->visible(fn (): bool => $this->office !== null && $this->unit === null),
                TextColumn::make('rank')->label(__('Rank'))->visible(fn (): bool => $this->unit !== null),
                TextColumn::make('line_manager')->label(__('Line manager'))->placeholder('—')->visible(fn (): bool => $this->unit !== null),
                TextColumn::make('officials')->label(__('Officials'))->listWithLineBreaks()->placeholder('—')->visible(fn (): bool => $this->unit !== null),
                TextColumn::make('active')->label(__('In use'))->badge()
                    ->state(fn (array $record): string => ($record['active'] ?? false) ? __('Active') : __('Not active'))
                    ->color(fn (string $state): string => $state === __('Active') ? 'success' : 'gray'),
                TextColumn::make('translations')->label(__('Translated'))->listWithLineBreaks(),
            ])
            ->recordActions([
                Action::make('units')
                    ->label(__('Units'))
                    ->icon('heroicon-o-list-bullet')
                    ->color('gray')
                    ->visible(fn (): bool => $this->office === null)
                    ->action(fn (array $record) => $this->openOffice(self::text($record, 'id'))),
                Action::make('positions')
                    ->label(__('Positions'))
                    ->icon('heroicon-o-list-bullet')
                    ->color('gray')
                    ->visible(fn (): bool => $this->office !== null && $this->unit === null)
                    ->action(fn (array $record) => $this->openUnit(self::text($record, 'id'))),
                Action::make('edit')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (): bool => $this->unit === null)
                    ->fillForm(fn (array $record): array => ['name' => $record['name'] ?? null, 'active' => $record['active'] ?? false])
                    ->modalDescription(__('A changed name needs its translations approved again.'))
                    ->schema([self::name(), Toggle::make('active')->label(__('Active'))])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $changes = self::changes($data, $record, ['name']);
                        if ($changes === []) {
                            return false;
                        }
                        $id = self::text($record, 'id') ?? '';
                        $this->office === null
                            ? app(OrgDirectory::class)->changeOffice(StepUpCode::user(), $id, $changes)
                            : app(OrgDirectory::class)->changeUnit(StepUpCode::user(), $id, $changes);

                        return true;
                    }, self::REFUSALS)),
                Action::make('editPosition')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (): bool => $this->unit !== null)
                    ->fillForm(fn (array $record): array => [
                        'title' => $record['title'] ?? null, 'rank' => $record['rank'] ?? null,
                        'parent_position_id' => $record['parent_position_id'] ?? null, 'active' => $record['active'] ?? false,
                    ])
                    ->modalDescription(__('A changed line manager changes who may see open cases. A changed title needs its translations approved again.'))
                    ->schema(fn (array $record): array => [...$this->positionFields(self::text($record, 'id')), Toggle::make('active')->label(__('Active'))])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $changes = self::changes($data, $record, ['title', 'parent_position_id']);
                        if (self::rank($data) !== ($record['rank'] ?? null)) {
                            $changes['rank'] = self::rank($data);
                        }
                        if ($changes === []) {
                            return false;
                        }
                        app(OrgDirectory::class)->changePosition(StepUpCode::user(), self::text($record, 'id') ?? '', $changes);

                        return true;
                    }, self::REFUSALS)),
                Action::make('addOfficial')
                    ->label(__('Add an official'))
                    ->icon('heroicon-o-user-plus')
                    ->color('gray')
                    ->visible(fn (): bool => $this->unit !== null)
                    ->schema([self::displayName()])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, fn (): bool => app(OrgDirectory::class)->addOfficial(
                        StepUpCode::user(), self::text($record, 'id') ?? '', self::text($data, 'display_name') ?? '',
                    ) !== '', self::REFUSALS)),
                Action::make('editOfficial')
                    ->label(__('Edit an official'))
                    ->icon('heroicon-o-user')
                    ->color('gray')
                    ->visible(fn (array $record): bool => $this->unit !== null && ($record['official_rows'] ?? []) !== [])
                    ->modalDescription(__('Moving an official changes who may see open cases about them.'))
                    ->schema(fn (array $record): array => [
                        Select::make('official_id')->label(__('Official'))->required()->live()
                            ->options(self::officialOptions($record))
                            ->afterStateUpdated(function (?string $state, Set $set) use ($record): void {
                                $official = self::official($record, $state);
                                $set('display_name', $official['display_name'] ?? null);
                                $set('position_id', $official === null ? null : self::text($record, 'id'));
                                $set('active', ($official['active'] ?? false) === true);
                            }),
                        self::displayName()->visible(fn (Get $get): bool => $get('official_id') !== null),
                        Select::make('position_id')->label(__('Position'))->required()->searchable()
                            ->visible(fn (Get $get): bool => $get('official_id') !== null)
                            ->options(fn (): array => $this->positionTitles(true)),
                        Toggle::make('active')->label(__('Active'))->visible(fn (Get $get): bool => $get('official_id') !== null),
                    ])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $official = self::official($record, self::text($data, 'official_id'));
                        if ($official === null) {
                            return false;
                        }
                        $changes = self::changes($data, $official + ['position_id' => self::text($record, 'id')], ['display_name', 'position_id']);
                        if ($changes === []) {
                            return false;
                        }
                        app(OrgDirectory::class)->changeOfficial(StepUpCode::user(), self::str($official, 'id'), $changes);

                        return true;
                    }, self::REFUSALS)),
            ]);
    }

    /**
     * Filament reads the rows again after an action, in the same request:
     * the directory is read again too, so a change shows at once.
     */
    public function flushCachedTableRecords(): void
    {
        $this->tree = null;
        $this->cachedTableRecords = null;
    }

    /** @return list<array<string, mixed>> */
    private function tree(): array
    {
        return $this->tree ??= app(OrgDirectory::class)->tree(StepUpCode::user());
    }

    /** @return ?array<string, mixed> */
    private function officeNode(): ?array
    {
        foreach ($this->tree() as $office) {
            if ($this->office !== null && $office['id'] === $this->office) {
                return $office;
            }
        }

        return null;
    }

    /** @return ?array<string, mixed> the chosen unit, only inside the chosen office */
    private function unitNode(): ?array
    {
        foreach (self::list($this->officeNode()['units'] ?? []) as $unit) {
            if ($this->unit !== null && $unit['id'] === $this->unit) {
                return $unit;
            }
        }

        return null;
    }

    /**
     * Every position, by id, labelled with its office and unit.
     *
     * @return array<string, string>
     */
    private function positionTitles(bool $activeOnly): array
    {
        $titles = [];
        foreach ($this->tree() as $office) {
            foreach (self::list($office['units']) as $unit) {
                foreach (self::list($unit['positions']) as $position) {
                    if (! $activeOnly || ($position['active'] ?? false) === true) {
                        $titles[self::str($position, 'id')] = self::str($office, 'code').' / '.self::str($unit, 'code').' / '
                            .self::str($position, 'code').' · '.self::str($position, 'title');
                    }
                }
            }
        }

        return $titles;
    }

    /** @return list<Select|TextInput> title, rank and line manager; $self is never its own line manager */
    private function positionFields(?string $self): array
    {
        return [
            TextInput::make('title')->label(__('Title (English)'))->required()->minLength(2)->maxLength(160),
            TextInput::make('rank')->label(__('Rank'))->required()->integer()->minValue(1)->maxValue(20)
                ->helperText(__('1 to 20; higher is more senior.')),
            Select::make('parent_position_id')->label(__('Line manager'))->searchable()->placeholder(__('None'))
                ->options(fn (): array => array_diff_key($this->positionTitles(true), [$self ?? '' => true])),
        ];
    }

    /** @return array<string, string> the active woredas, by id */
    private function woredas(): array
    {
        $woredas = [];
        foreach (app(Geography::class)->woredas(StepUpCode::user()) as $woreda) {
            if ($woreda['active']) {
                $woredas[$woreda['id']] = $woreda['code'].' · '.$woreda['name'];
            }
        }

        return $woredas;
    }

    /**
     * @param  array<string, mixed>  $record  a position row
     * @return array<string, string>
     */
    private static function officialOptions(array $record): array
    {
        $options = [];
        foreach (self::list($record['official_rows'] ?? []) as $official) {
            $options[self::str($official, 'id')] = self::str($official, 'display_name');
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $record  a position row
     * @return ?array<string, mixed>
     */
    private static function official(array $record, ?string $officialId): ?array
    {
        foreach (self::list($record['official_rows'] ?? []) as $official) {
            if ($officialId !== null && ($official['id'] ?? null) === $officialId) {
                return $official;
            }
        }

        return null;
    }

    /**
     * The text fields in $fields, and active, that differ from $record.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $record
     * @param  list<string>  $fields
     * @return array<string, string|bool|null>
     */
    private static function changes(array $data, array $record, array $fields): array
    {
        $changes = [];
        foreach ($fields as $field) {
            $value = self::text($data, $field);
            if ($value !== ($record[$field] ?? null)) {
                $changes[$field] = $value;
            }
        }
        $active = ($data['active'] ?? false) === true;
        if ($active !== ($record['active'] ?? false)) {
            $changes['active'] = $active;
        }

        return $changes;
    }

    private static function code(): TextInput
    {
        return TextInput::make('code')->label(__('Code'))->required()->maxLength(16)->regex('/^[A-Z][A-Z0-9-]{1,15}$/')
            ->helperText(__('A capital letter, then 1 to 15 capitals, digits or hyphens.'));
    }

    private static function name(): TextInput
    {
        return TextInput::make('name')->label(__('Name (English)'))->required()->minLength(2)->maxLength(160);
    }

    private static function displayName(): TextInput
    {
        return TextInput::make('display_name')->label(__('Display name'))->required()->minLength(2)->maxLength(160)
            ->helperText(__('As the citizen site shows the official, for example a title and surname.'));
    }

    /**
     * One line per locale: whether $field has an approved translation.
     *
     * @return list<string>
     */
    private static function translations(mixed $translated, string $field): array
    {
        $lines = [];
        foreach (DirectoryTable::LOCALES as $locale) {
            $done = is_array($translated) && is_array($translated[$locale] ?? null) && ($translated[$locale][$field] ?? false) === true;
            $lines[] = $locale.': '.($done ? __($field) : __('none'));
        }

        return $lines;
    }

    /** @return list<array<string, mixed>> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    /** @param  array<string, mixed>  $data */
    private static function rank(array $data): ?int
    {
        $value = $data['rank'] ?? null;

        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);
    }

    /** @param  array<string, mixed>  $data */
    private static function str(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
