<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Translation\ApproveUiTranslation;
use App\Actions\Translation\EditUiTranslation;
use App\Actions\Translation\TranslationEditor;
use App\Domain\Translation\TranslationAccessRefused;
use App\Domain\Translation\TranslationNotFound;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Models\StaffUser;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\Paginator;

/**
 * D14, the translation editor (staff-console-map.md §5, §7; i18n.md §4;
 * Q110; issue #445), over TranslationEditor (#299), EditUiTranslation and
 * ApproveUiTranslation (#92). A translator or language reviewer for a
 * language sees its strings with their English and state, searches and
 * filters them, and saves a translation as a draft; a different language
 * reviewer for the language approves it. The database checks the role,
 * the placeholders and the plural forms. The coverage of every language
 * shows above the strings. Human translators only: nothing on this page
 * writes text for them.
 */
final class TranslationsPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [TranslationAccessRefused::class, TranslationNotFound::class];

    public const PER_PAGE = 25;

    /** @var ?array{edit: list<string>, approve: list<string>} read once per request */
    private ?array $abilities = null;

    protected string $view = 'filament.admin.pages.translations';

    protected static ?string $slug = 'translations';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-language';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(AdminPanelAccess::class)->hasAny($user, ['translator', 'language_reviewer']);
    }

    public static function getNavigationLabel(): string
    {
        return __('Translations');
    }

    public function getTitle(): string
    {
        return __('Translations');
    }

    /**
     * For each language, the keys in each state and whether it is ready for
     * citizens.
     *
     * @return list<array{locale: string, keys: int, missing: int, draft: int, stale: int, approved: int, citizen_keys: int, citizen_approved: int, citizen_ready: bool}>
     */
    public function coverage(): array
    {
        return app(TranslationEditor::class)->coverage(StepUpCode::user());
    }

    /**
     * One page of strings in $locale, keyed by key; one more than a page is
     * read to know whether another page follows.
     *
     * @return Paginator<string, array<string, mixed>>
     */
    public function strings(string $locale, ?string $state, ?string $search, int $page, int $perPage): Paginator
    {
        $rows = [];
        $found = app(TranslationEditor::class)->strings(StepUpCode::user(), $locale, $state, $search, $perPage + 1, ($page - 1) * $perPage);
        foreach ($found as $string) {
            $rows[$string['key']] = $string + [
                'locale' => $locale,
                'who' => self::who($string['translated_by_name'], $string['approved_by_name']),
            ];
        }

        /** @var Paginator<string, array<string, mixed>> $paginator */
        $paginator = new Paginator($rows, $perPage, $page);

        return $paginator;
    }

    public static function who(?string $translatedBy, ?string $approvedBy): ?string
    {
        $parts = [];
        if ($translatedBy !== null) {
            $parts[] = __('Translated by :name', ['name' => $translatedBy]);
        }
        if ($approvedBy !== null) {
            $parts[] = __('approved by :name', ['name' => $approvedBy]);
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /** @return array<string, string> */
    public static function states(): array
    {
        return [
            'missing' => __('Missing'),
            'draft' => __('Draft'),
            'stale' => __('Stale: the English changed'),
            'approved' => __('Approved'),
        ];
    }

    public function table(Table $table): Table
    {
        $locales = $this->abilities()['edit'];

        return $table
            ->records(fn (?array $filters, ?string $search, int|string $page, int|string $recordsPerPage): Paginator => $this->strings(
                self::locale($filters, $locales),
                self::chosen($filters, 'state'),
                $search,
                max(1, (int) $page),
                max(1, (int) $recordsPerPage),
            ))
            ->searchable()
            ->paginated([self::PER_PAGE, 50, 100])
            ->defaultPaginationPageOption(self::PER_PAGE)
            ->filters([
                SelectFilter::make('locale')->label(__('Language'))
                    ->options(array_combine($locales, $locales))
                    ->default($locales[0] ?? null)
                    ->selectablePlaceholder(false),
                SelectFilter::make('state')->label(__('State'))->options(self::states()),
            ])
            ->columns([
                TextColumn::make('key')->label(__('Key'))->fontFamily('mono')->wrap(),
                TextColumn::make('english')->label(__('English'))->wrap(),
                TextColumn::make('text')->label(__('Translation'))->wrap()->placeholder(__('Not translated'))
                    ->description(fn (array $record): ?string => is_string($record['who'] ?? null) ? $record['who'] : null),
                TextColumn::make('state')->label(__('State'))->badge()
                    ->formatStateUsing(fn (string $state): string => self::states()[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'approved' => 'success',
                        'draft' => 'info',
                        'stale' => 'warning',
                        default => 'danger',
                    }),
            ])
            ->recordActions([
                Action::make('translate')
                    ->label(__('Translate'))
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (array $record): bool => in_array($record['locale'], $this->abilities()['edit'], true))
                    ->modalDescription(fn (array $record): string => __('English: :text', ['text' => $record['english']]))
                    ->fillForm(fn (array $record): array => ['text' => $record['text']])
                    ->schema([
                        Textarea::make('text')->label(__('Translation'))->required()->maxLength(4000)->rows(4)
                            ->helperText(__('Keep every placeholder, such as :name, as it is. A different language reviewer approves the translation before citizens see it.')),
                    ])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $text = is_string($data['text'] ?? null) ? trim($data['text']) : '';
                        if ($text === $record['text'] && $record['state'] !== 'stale') {
                            return false;
                        }
                        app(EditUiTranslation::class)->handle(StepUpCode::user(), $record['key'], $record['locale'], $text, StaffAddress::current());

                        return true;
                    }, self::REFUSALS)),
                Action::make('approve')
                    ->label(__('Approve'))
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (array $record): bool => $record['state'] === 'draft' && ! $record['mine']
                        && in_array($record['locale'], $this->abilities()['approve'], true))
                    ->requiresConfirmation()
                    ->modalDescription(fn (array $record): string => __('Citizens then see ":text" for ":english".', ['text' => $record['text'], 'english' => $record['english']]))
                    ->action(fn (array $record, Action $action) => ConsoleChange::run($action, fn (): bool => app(ApproveUiTranslation::class)->handle(
                        StepUpCode::user(), $record['key'], $record['locale'], StaffAddress::current(),
                    ) !== '', self::REFUSALS)),
            ]);
    }

    /**
     * The language chosen in the filter when the person works in it, else
     * their first: a value sent by hand for another language is not read.
     *
     * @param  array<string, mixed>|null  $filters
     * @param  list<string>  $locales
     */
    private static function locale(?array $filters, array $locales): string
    {
        $chosen = self::chosen($filters, 'locale');

        return $chosen !== null && in_array($chosen, $locales, true) ? $chosen : ($locales[0] ?? 'am');
    }

    /** @param array<string, mixed>|null $filters */
    private static function chosen(?array $filters, string $name): ?string
    {
        $value = $filters[$name]['value'] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return array{edit: list<string>, approve: list<string>} */
    private function abilities(): array
    {
        return $this->abilities ??= app(TranslationEditor::class)->abilities(StepUpCode::user());
    }
}
