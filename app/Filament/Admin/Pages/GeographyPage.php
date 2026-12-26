<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Directory\DirectoryTable;
use App\Actions\Directory\Geography;
use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Directory\DirectoryCodeTaken;
use App\Domain\Directory\DirectoryEntryNotFound;
use App\Filament\Admin\Pages\Concerns\ContentOwnersOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StepUpCode;
use App\Support\Locale\Locales;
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
use UnitEnum;

/**
 * D02, the geography (staff-console-map.md §5; issue #426), over
 * Geography (#291): the region's woredas, and the kebeles of one woreda
 * at a time. A content owner adds and edits them; codes never change and
 * a kebele stays in its woreda. A place is retired by making it not
 * active. ⚠ The official list comes from the client (Q06); until then the
 * data is synthetic (A08).
 */
final class GeographyPage extends Page implements HasTable
{
    use ContentOwnersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [DirectoryChangeRefused::class, DirectoryCodeTaken::class, DirectoryEntryNotFound::class];

    protected string $view = 'filament.admin.pages.geography';

    protected static ?string $slug = 'geography';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Organisation';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-map';

    /** The woreda whose kebeles are listed; null lists the woredas. Only openWoreda() sets it. */
    #[Locked]
    public ?string $woreda = null;

    public static function getNavigationLabel(): string
    {
        return __('Geography');
    }

    public function getTitle(): string
    {
        $woreda = $this->woreda === null ? null : $this->woredaRow($this->woreda);

        return $woreda === null ? __('Geography') : __('Kebeles of :woreda', ['woreda' => $woreda['code'].' · '.$woreda['name']]);
    }

    /**
     * The woredas, or the chosen woreda's kebeles, keyed by id.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $user = StepUpCode::user();
        $list = $this->woreda === null ? app(Geography::class)->woredas($user) : app(Geography::class)->kebeles($user, $this->woreda);
        $rows = [];
        foreach ($list as $place) {
            $rows[$place['id']] = $place + ['translations' => self::translations($place['translated'])];
            // The approved name in each language, as in the prototype's D02 (issue #1237).
            foreach (DirectoryTable::LOCALES as $locale) {
                $rows[$place['id']]['name_'.$locale] = $place['names'][$locale] ?? null;
            }
        }

        return $rows;
    }

    public function openWoreda(?string $woredaId): void
    {
        $this->woreda = $woredaId !== null && $this->woredaRow($woredaId) !== null ? $woredaId : null;
        $this->resetTable();
    }

    /** @return array<string, string> */
    public static function kinds(): array
    {
        return ['urban' => __('Urban'), 'rural' => __('Rural')];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label(__('All woredas'))
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->visible(fn (): bool => $this->woreda !== null)
                ->action(fn () => $this->openWoreda(null)),
            Action::make('addWoreda')
                ->label(__('Add a woreda'))
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => $this->woreda === null)
                ->modalDescription(__('The code never changes once it is saved.'))
                ->schema([self::code(), self::name(), Select::make('kind')->label(__('Kind'))->required()->options(self::kinds())])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(Geography::class)->addWoreda(
                    StepUpCode::user(), self::text($data, 'code') ?? '', self::text($data, 'name') ?? '', self::text($data, 'kind') ?? '',
                ) !== '', self::REFUSALS)),
            Action::make('addKebele')
                ->label(__('Add a kebele'))
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => $this->woreda !== null)
                ->modalDescription(__('The code never changes, and the kebele stays in this woreda.'))
                ->schema([self::code(), self::name()])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(Geography::class)->addKebele(
                    StepUpCode::user(), $this->woreda ?? '', self::text($data, 'code') ?? '', self::text($data, 'name') ?? '',
                ) !== '', self::REFUSALS)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(fn (): string => $this->woreda === null ? __('No woreda yet.') : __('No kebele in this woreda yet.'))
            ->columns([
                TextColumn::make('code')->label(__('Code'))->fontFamily('mono'),
                TextColumn::make('name')->label(__('Name'))->wrap(),
                TextColumn::make('kind')->label(__('Kind'))
                    ->visible(fn (): bool => $this->woreda === null)
                    ->formatStateUsing(fn (string $state): string => self::kinds()[$state] ?? $state),
                TextColumn::make('kebeles')->label(__('Kebeles'))
                    ->visible(fn (): bool => $this->woreda === null)
                    ->state(fn (array $record): string => __(':active of :all active', ['active' => $record['active_kebeles'] ?? 0, 'all' => $record['kebeles'] ?? 0])),
                TextColumn::make('active')->label(__('Offered'))->badge()
                    ->state(fn (array $record): string => ($record['active'] ?? false) ? __('Active') : __('Not active'))
                    ->color(fn (string $state): string => $state === __('Active') ? 'success' : 'gray'),
                TextColumn::make('translations')->label(__('Translated'))->listWithLineBreaks(),
                ...array_map(
                    fn (string $locale): TextColumn => TextColumn::make('name_'.$locale)->label(Locales::nativeName($locale))->wrap()
                        ->placeholder(__('Not translated yet'))
                        ->extraAttributes(['lang' => $locale]),
                    DirectoryTable::LOCALES,
                ),
            ])
            ->recordActions([
                Action::make('kebeles')
                    ->label(__('Kebeles'))
                    ->icon('heroicon-o-list-bullet')
                    ->color('gray')
                    ->visible(fn (): bool => $this->woreda === null)
                    ->action(fn (array $record) => $this->openWoreda(self::text($record, 'id'))),
                Action::make('edit')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->fillForm(fn (array $record): array => ['name' => $record['name'] ?? null, 'kind' => $record['kind'] ?? null, 'active' => $record['active'] ?? false])
                    ->modalDescription(__('A place that is not active is no longer offered, and no new or changed case may use it; cases already there keep it. A changed name needs its translations approved again.'))
                    ->schema(fn (): array => [
                        self::name(),
                        ...($this->woreda === null ? [Select::make('kind')->label(__('Kind'))->required()->options(self::kinds())] : []),
                        Toggle::make('active')->label(__('Active')),
                    ])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $changes = [];
                        foreach ($this->woreda === null ? ['name', 'kind'] : ['name'] as $field) {
                            $value = self::text($data, $field);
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
                        $id = self::text($record, 'id') ?? '';
                        $this->woreda === null
                            ? app(Geography::class)->changeWoreda(StepUpCode::user(), $id, $changes)
                            : app(Geography::class)->changeKebele(StepUpCode::user(), $id, $changes);

                        return true;
                    }, self::REFUSALS)),
            ]);
    }

    /** @return ?array{id: string, code: string, name: string} */
    private function woredaRow(string $woredaId): ?array
    {
        foreach (app(Geography::class)->woredas(StepUpCode::user()) as $woreda) {
            if ($woreda['id'] === $woredaId) {
                return ['id' => $woreda['id'], 'code' => $woreda['code'], 'name' => $woreda['name']];
            }
        }

        return null;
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
