<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Directory\DirectoryTable;
use App\Actions\Directory\Geography;
use App\Actions\Directory\OrgDirectory;
use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Directory\DirectoryCodeTaken;
use App\Domain\Directory\DirectoryEntryNotFound;
use App\Filament\Admin\Pages\Concerns\ContentOwnersOnly;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Locked;

/**
 * D01 part a, the organisation directory (staff-console-map.md §5; issue
 * #428), over OrgDirectory (#293): the offices, and the units of one
 * office at a time. A content owner adds and edits them; codes never
 * change and a unit stays in its office. Positions and officials follow
 * in part b.
 */
final class OrgDirectoryPage extends Page implements HasTable
{
    use ContentOwnersOnly;
    use InteractsWithTable;

    public const REFUSALS = [DirectoryChangeRefused::class, DirectoryCodeTaken::class, DirectoryEntryNotFound::class];

    protected string $view = 'filament.admin.pages.org-directory';

    protected static ?string $slug = 'org-directory';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    /** The office whose units are listed; null lists the offices. Only openOffice() sets it. */
    #[Locked]
    public ?string $office = null;

    public static function getNavigationLabel(): string
    {
        return __('Organisation directory');
    }

    public function getTitle(): string
    {
        $office = $this->office === null ? null : $this->officeRow($this->office);

        return $office === null ? __('Organisation directory') : __('Units of :office', ['office' => $office['code'].' · '.$office['name']]);
    }

    /**
     * The offices, or the chosen office's units, keyed by id.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $tree = app(OrgDirectory::class)->tree(StepUpCode::user());
        $rows = [];
        if ($this->office === null) {
            foreach ($tree as $office) {
                $active = count(array_filter($office['units'], fn (array $unit): bool => $unit['active']));
                $rows[$office['id']] = [
                    'id' => $office['id'], 'code' => $office['code'], 'name' => $office['name'], 'active' => $office['active'],
                    'woreda' => $office['woreda_name'] ?? __('Regional'),
                    'units' => __(':active of :all active', ['active' => $active, 'all' => count($office['units'])]),
                    'translations' => self::translations($office['translated']),
                ];
            }

            return $rows;
        }
        foreach ($tree as $office) {
            if ($office['id'] !== $this->office) {
                continue;
            }
            foreach ($office['units'] as $unit) {
                $rows[$unit['id']] = [
                    'id' => $unit['id'], 'code' => $unit['code'], 'name' => $unit['name'], 'active' => $unit['active'],
                    'positions' => count($unit['positions']), 'translations' => self::translations($unit['translated']),
                ];
            }
        }

        return $rows;
    }

    public function openOffice(?string $officeId): void
    {
        $this->office = $officeId !== null && $this->officeRow($officeId) !== null ? $officeId : null;
        $this->resetTable();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label(__('All offices'))
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->visible(fn (): bool => $this->office !== null)
                ->action(fn () => $this->openOffice(null)),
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
                ->visible(fn (): bool => $this->office !== null)
                ->modalDescription(__('The code never changes, and the unit stays in this office.'))
                ->schema([self::code(), self::name()])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(OrgDirectory::class)->addUnit(
                    StepUpCode::user(), $this->office ?? '', self::text($data, 'code') ?? '', self::text($data, 'name') ?? '',
                ) !== '', self::REFUSALS)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(fn (): string => $this->office === null ? __('No office yet.') : __('No unit in this office yet.'))
            ->columns([
                TextColumn::make('code')->label(__('Code'))->fontFamily('mono'),
                TextColumn::make('name')->label(__('Name'))->wrap(),
                TextColumn::make('woreda')->label(__('Woreda'))->visible(fn (): bool => $this->office === null),
                TextColumn::make('units')->label(__('Units'))->visible(fn (): bool => $this->office === null),
                TextColumn::make('positions')->label(__('Positions'))->visible(fn (): bool => $this->office !== null),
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
                Action::make('edit')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->fillForm(fn (array $record): array => ['name' => $record['name'] ?? null, 'active' => $record['active'] ?? false])
                    ->modalDescription(__('A changed name needs its translations approved again.'))
                    ->schema([self::name(), Toggle::make('active')->label(__('Active'))])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $changes = [];
                        $name = self::text($data, 'name');
                        if ($name !== ($record['name'] ?? null)) {
                            $changes['name'] = $name;
                        }
                        $active = ($data['active'] ?? false) === true;
                        if ($active !== ($record['active'] ?? false)) {
                            $changes['active'] = $active;
                        }
                        if ($changes === []) {
                            return false;
                        }
                        $id = self::text($record, 'id') ?? '';
                        $this->office === null
                            ? app(OrgDirectory::class)->changeOffice(StepUpCode::user(), $id, $changes)
                            : app(OrgDirectory::class)->changeUnit(StepUpCode::user(), $id, $changes);

                        return true;
                    }, self::REFUSALS)),
            ]);
    }

    /** @return ?array{id: string, code: string, name: string} */
    private function officeRow(string $officeId): ?array
    {
        foreach (app(OrgDirectory::class)->tree(StepUpCode::user()) as $office) {
            if ($office['id'] === $officeId) {
                return ['id' => $office['id'], 'code' => $office['code'], 'name' => $office['name']];
            }
        }

        return null;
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

    private static function code(): TextInput
    {
        return TextInput::make('code')->label(__('Code'))->required()->maxLength(16)->regex('/^[A-Z][A-Z0-9-]{1,15}$/')
            ->helperText(__('A capital letter, then 1 to 15 capitals, digits or hyphens.'));
    }

    private static function name(): TextInput
    {
        return TextInput::make('name')->label(__('Name (English)'))->required()->minLength(2)->maxLength(160);
    }

    /**
     * One line per locale: whether the name has an approved translation.
     *
     * @param  array<string, array<string, bool>>  $translated
     * @return list<string>
     */
    private static function translations(array $translated): array
    {
        $lines = [];
        foreach (DirectoryTable::LOCALES as $locale) {
            $lines[] = $locale.': '.(($translated[$locale]['name'] ?? false) ? __('name') : __('none'));
        }

        return $lines;
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
