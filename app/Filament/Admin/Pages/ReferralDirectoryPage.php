<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Directory\DirectoryTable;
use App\Actions\Directory\ReferralDestinations;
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
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * D09, the referral directory (staff-console-map.md §5; issue #424), over
 * ReferralDestinations (#289): the places the citizen site offers under
 * "Is this the right place?", and that an early closure refers a citizen
 * to. A content owner adds and edits them; the code never changes. The
 * translations are made in the D14 editor; this page shows which exist.
 */
final class ReferralDirectoryPage extends Page implements HasTable
{
    use ContentOwnersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [DirectoryChangeRefused::class, DirectoryCodeTaken::class, DirectoryEntryNotFound::class];

    /** The fields an edit may change, besides active. */
    private const TEXTS = ['kind', 'name', 'contact', 'hours'];

    protected string $view = 'filament.admin.pages.referral-directory';

    protected static ?string $slug = 'referral-directory';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Case configuration';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 6;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-top-right-on-square';

    public static function getNavigationLabel(): string
    {
        return __('Referral directory');
    }

    public function getTitle(): string
    {
        return __('Referral directory');
    }

    /**
     * Keyed by id, active ones first, then by code.
     *
     * @return array<string, array{id: string, code: string, kind: string, name: string, contact: string, hours: ?string, active: bool, translated: array<string, array<string, bool>>, translations: list<string>, languages: string}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(ReferralDestinations::class)->list(StepUpCode::user()) as $destination) {
            $rows[$destination['id']] = $destination + [
                'translations' => self::translations($destination['translated']),
                'languages' => self::languages($destination['translated']),
            ];
        }

        return $rows;
    }

    /** @return array<string, string> */
    public static function kinds(): array
    {
        return [
            'anti_corruption' => __('Anti-corruption'), 'ombudsman' => __('Ombudsman'), 'human_rights' => __('Human rights'),
            'police' => __('Police'), 'court' => __('Court'), 'other' => __('Other'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add')
                ->label(__('Add a destination'))
                ->icon('heroicon-o-plus')
                ->modalDescription(__('The code never changes once it is saved.'))
                ->schema([
                    TextInput::make('code')->label(__('Code'))->required()->minLength(2)->maxLength(16)
                        ->regex('/^[A-Z0-9-]+$/')->helperText(__('Capitals, digits and hyphens, for example ACC-HARAR.')),
                    ...self::fields(),
                ])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(ReferralDestinations::class)->add(
                    StepUpCode::user(), self::text($data, 'code') ?? '', self::text($data, 'kind') ?? '',
                    self::text($data, 'name') ?? '', self::text($data, 'contact') ?? '', self::text($data, 'hours'),
                ) !== '', self::REFUSALS)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No referral destination yet.'))
            ->columns([
                TextColumn::make('code')->label(__('Code'))->fontFamily('mono'),
                TextColumn::make('kind')->label(__('Kind'))->formatStateUsing(fn (string $state): string => self::kinds()[$state] ?? $state),
                TextColumn::make('name')->label(__('Name'))->wrap(),
                TextColumn::make('contact')->label(__('Contact'))->wrap(),
                TextColumn::make('hours')->label(__('Hours'))->wrap()->placeholder('—'),
                TextColumn::make('active')->label(__('Shown'))->badge()
                    ->state(fn (array $record): string => ($record['active'] ?? false) ? __('Active') : __('Not active'))
                    ->color(fn (string $state): string => $state === __('Active') ? 'success' : 'gray'),
                TextColumn::make('translations')->label(__('Translated'))->listWithLineBreaks(),
                TextColumn::make('languages')->label(__('Languages')),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->fillForm(fn (array $record): array => [
                        'kind' => $record['kind'] ?? null, 'name' => $record['name'] ?? null, 'contact' => $record['contact'] ?? null,
                        'hours' => $record['hours'] ?? null, 'active' => $record['active'] ?? false,
                    ])
                    ->modalDescription(__('A changed name or hours needs its translations approved again in the translation editor.'))
                    ->schema([...self::fields(), Toggle::make('active')->label(__('Offer it on the citizen sites and for early closures'))])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $changes = [];
                        foreach (self::TEXTS as $field) {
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
                        app(ReferralDestinations::class)->change(StepUpCode::user(), self::text($record, 'id') ?? '', $changes);

                        return true;
                    }, self::REFUSALS)),
            ]);
    }

    /** @return list<Select|TextInput|Textarea> the fields an add and an edit share */
    private static function fields(): array
    {
        return [
            Select::make('kind')->label(__('Kind'))->required()->options(self::kinds()),
            TextInput::make('name')->label(__('Name (English)'))->required()->minLength(2)->maxLength(160),
            Textarea::make('contact')->label(__('Contact'))->required()->minLength(2)->maxLength(500)
                ->helperText(__('Address, telephone or website, as the citizen will read it.')),
            TextInput::make('hours')->label(__('Hours (optional)'))->minLength(2)->maxLength(200),
        ];
    }

    /**
     * One line per locale: which of name and hours have an approved translation.
     *
     * @param  array<string, array<string, bool>>  $translated
     * @return list<string>
     */
    private static function translations(array $translated): array
    {
        $lines = [];
        foreach (DirectoryTable::LOCALES as $locale) {
            $done = array_keys(array_filter($translated[$locale] ?? []));
            $lines[] = $locale.': '.($done === [] ? __('none') : implode(', ', $done));
        }

        return $lines;
    }

    /**
     * The prototype's D09 count (issue #1237): English, and each language
     * whose name has an approved translation of the current English, such
     * as "3 of 4 languages".
     *
     * @param  array<string, array<string, bool>>  $translated
     */
    public static function languages(array $translated): string
    {
        $named = count(array_filter(DirectoryTable::LOCALES, fn (string $locale): bool => ($translated[$locale]['name'] ?? false) === true));

        return __(':count of :all languages', ['count' => 1 + $named, 'all' => 1 + count(DirectoryTable::LOCALES)]);
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
