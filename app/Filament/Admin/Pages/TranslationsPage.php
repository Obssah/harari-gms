<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Translation\ApproveUiTranslation;
use App\Actions\Translation\EditUiTranslation;
use App\Actions\Translation\ExportTranslationKit;
use App\Actions\Translation\ExportUiTranslations;
use App\Actions\Translation\ImportTranslationKit;
use App\Actions\Translation\TranslationEditor;
use App\Domain\Translation\TranslationAccessRefused;
use App\Domain\Translation\TranslationNotFound;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Filament\Support\TemporaryUploads;
use App\Models\StaffUser;
use App\Support\Translation\TranslationFile;
use App\Support\Translation\TranslationFileException;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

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
 *
 * The translator kit (#94; issue #1008) is downloaded and imported here
 * too, for translators who work in a spreadsheet: the download is built
 * for one request and not kept; an import saves drafts only, through the
 * same database function as the Translate action.
 */
final class TranslationsPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [TranslationAccessRefused::class, TranslationNotFound::class];

    public const PER_PAGE = 25;

    /** Kit file types offered, most familiar first. */
    public const KIT_FORMATS = ['xlsx', 'csv', 'xliff', 'json'];

    /** The content type each kit download is sent with. */
    private const KIT_TYPES = [
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'csv' => 'text/csv; charset=UTF-8',
        'xliff' => 'application/xliff+xml',
        'json' => 'application/json',
    ];

    /** @var ?array{edit: list<string>, approve: list<string>} read once per request */
    private ?array $abilities = null;

    protected string $view = 'filament.admin.pages.translations';

    protected static ?string $slug = 'translations';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Content & channels';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 2;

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
     * The prototype's D14 tiles (issue #1227): for each language, the share
     * of its keys approved, the counts, and whether it is ready for
     * citizens.
     *
     * @param  list<array{locale: string, keys: int, missing: int, draft: int, stale: int, approved: int, citizen_keys: int, citizen_approved: int, citizen_ready: bool}>  $coverage
     * @return list<array{locale: string, language: string, percent: int, approved: int, keys: int, ready: bool}>
     */
    public static function tiles(array $coverage): array
    {
        return array_map(fn (array $row): array => [
            'locale' => $row['locale'],
            'language' => AdminHome::language($row['locale']),
            // Rounded down, so a language is at 100% only when every key is approved.
            'percent' => $row['keys'] === 0 ? 0 : intdiv($row['approved'] * 100, $row['keys']),
            'approved' => $row['approved'],
            'keys' => $row['keys'],
            'ready' => $row['citizen_ready'],
        ], $coverage);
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

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('download_kit')
                ->label(__('Download translator kit'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn (): bool => $this->kitLocales() !== [])
                ->modalDescription(__('Every string of the language, with its English and its current text. Fill in the language\'s column only; keep the key column and every placeholder, such as :name, as they are. Then import the file here.'))
                ->schema([
                    Select::make('locale')->label(__('Language'))
                        ->options(fn (): array => array_combine($this->kitLocales(), $this->kitLocales()))
                        ->default(fn (): ?string => $this->kitLocales()[0] ?? null)
                        ->required()
                        ->selectablePlaceholder(false),
                    Select::make('format')->label(__('File type'))
                        ->options(self::kitFormats())
                        ->default('xlsx')
                        ->required()
                        ->selectablePlaceholder(false),
                ])
                ->modalSubmitActionLabel(__('Download'))
                ->action(fn (array $data, Action $action): ?StreamedResponse => $this->downloadKit($action, $data)),
            Action::make('import_kit')
                ->label(__('Import translator kit'))
                ->icon('heroicon-o-arrow-up-tray')
                ->visible(fn (): bool => $this->kitLocales() !== [])
                ->modalDescription(__('Every filled-in string is saved as a draft. A different language reviewer approves it before citizens see it. Empty rows are skipped.'))
                ->schema([
                    Select::make('locale')->label(__('Language'))
                        ->options(fn (): array => array_combine($this->kitLocales(), $this->kitLocales()))
                        ->default(fn (): ?string => $this->kitLocales()[0] ?? null)
                        ->required()
                        ->selectablePlaceholder(false),
                    FileUpload::make('file')->label(__('Translator kit'))->required()->storeFiles(false)->previewable(false)
                        ->maxSize(intdiv(TranslationFile::MAX_BYTES, 1024))
                        ->helperText(__('The file downloaded here, filled in: Excel, CSV, XLIFF or JSON, up to 5 MB.')),
                ])
                ->modalSubmitActionLabel(__('Import'))
                ->action(fn (array $data, Action $action) => $this->importKit($action, $data)),
        ];
    }

    /** @return array<string, string> */
    public static function kitFormats(): array
    {
        return [
            'xlsx' => __('Excel (.xlsx)'),
            'csv' => __('CSV (.csv)'),
            'xliff' => __('XLIFF (.xlf)'),
            'json' => __('JSON (.json)'),
        ];
    }

    /**
     * The kit languages the person works in.
     *
     * @return list<string>
     */
    public function kitLocales(): array
    {
        return array_values(array_intersect($this->abilities()['edit'], ExportUiTranslations::LOCALES));
    }

    /**
     * Builds the kit in a directory of its own, sends it, and deletes it:
     * nothing of it stays on the server.
     *
     * @param  array<string, mixed>  $data
     */
    public function downloadKit(Action $action, array $data): ?StreamedResponse
    {
        $locale = is_string($data['locale'] ?? null) ? $data['locale'] : '';
        $format = is_string($data['format'] ?? null) ? $data['format'] : '';
        if (! in_array($locale, $this->kitLocales(), true) || ! in_array($format, self::KIT_FORMATS, true)) {
            Notification::make()->danger()->title(__('Not downloaded'))->body(__('Choose one of your languages and a file type.'))->send();
            $action->halt();

            return null;
        }

        $directory = storage_path('app/private/translator-kits/'.(string) Str::uuid7());
        try {
            $path = app(ExportTranslationKit::class)->handle($locale, $format, $directory);
            $bytes = (string) file_get_contents($path);
        } finally {
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }

        $name = sprintf('gms-%s-translator-kit-%s.%s', $locale, now('UTC')->format('Ymd'), TranslationFile::FORMATS[$format]);

        return response()->streamDownload(function () use ($bytes): void {
            echo $bytes;
        }, $name, ['Content-Type' => self::KIT_TYPES[$format]]);
    }

    /** @param  array<string, mixed>  $data */
    public function importKit(Action $action, array $data): void
    {
        $locale = is_string($data['locale'] ?? null) ? $data['locale'] : '';
        $file = TemporaryUploads::one($data['file'] ?? null);

        try {
            if (! in_array($locale, $this->kitLocales(), true)) {
                throw new TranslationFileException('locale');
            }
            $path = $file?->exists() === true ? $file->getRealPath() : false;
            if ($file === null || $path === false) {
                throw new TranslationFileException('missing');
            }

            $report = app(ImportTranslationKit::class)->handle(
                StepUpCode::user(), $locale, $path, $file->getClientOriginalName(), StaffAddress::current(),
            );
        } catch (TranslationFileException $e) {
            Notification::make()->danger()->title(__('Not imported'))->body(self::fileProblem($e->reason))->send();
            $action->halt();

            return;
        } catch (AuthorizationException) {
            Notification::make()->danger()->title(__('Not imported'))->body(__('Only a translator or language reviewer for the language imports its strings.'))->send();
            $action->halt();

            return;
        } finally {
            if ($file !== null) {
                TemporaryUploads::discard($file);
            }
        }

        $lines = [__(':count saved as drafts, waiting for a reviewer.', ['count' => count($report['saved'])])];
        if ($report['unchanged'] !== []) {
            $lines[] = __(':count unchanged.', ['count' => count($report['unchanged'])]);
        }
        if ($report['rejected'] !== []) {
            $reasons = [];
            foreach ($report['rejected'] as $key => $reason) {
                $reasons[] = $key.' ('.self::rejection($reason).')';
            }
            $lines[] = __(':count not saved: :keys', ['count' => count($report['rejected']), 'keys' => implode(', ', array_slice($reasons, 0, 10)).(count($reasons) > 10 ? ' …' : '')]);
        }
        if ($report['warnings'] !== []) {
            $lines[] = __(':count saved with a warning to check: :keys', ['count' => count($report['warnings']), 'keys' => implode(', ', array_slice(array_keys($report['warnings']), 0, 10)).(count($report['warnings']) > 10 ? ' …' : '')]);
        }
        if ($report['unknown'] !== []) {
            $lines[] = __(':count rows with a key the system does not know were ignored.', ['count' => count($report['unknown'])]);
        }

        $notification = Notification::make()->title(__('Translator kit imported'))->body(implode("\n", $lines));
        ($report['rejected'] === [] ? $notification->success() : $notification->warning())->persistent()->send();
    }

    /** A sentence for a file that could not be read. */
    public static function fileProblem(string $reason): string
    {
        return match ($reason) {
            'format' => __('That file type is not a translator kit. Use Excel, CSV, XLIFF or JSON.'),
            'size' => __('The file is larger than 5 MB.'),
            'encoding' => __('The file is not saved as UTF-8. Save it again as UTF-8 and import it.'),
            'columns' => __('The file\'s columns are not those of the kit. Keep the key column and the language\'s column as they were downloaded.'),
            'locale' => __('Choose one of your languages.'),
            'missing' => __('The file is no longer here. Choose it again.'),
            default => __('The file could not be read.'),
        };
    }

    /** A few words for why one string was not saved. */
    public static function rejection(string $reason): string
    {
        return match ($reason) {
            'placeholders' => __('placeholders differ from the English'),
            'script' => __('not in the language\'s script'),
            'plural_incomplete' => __('a plural form is empty'),
            default => __('refused'),
        };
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
