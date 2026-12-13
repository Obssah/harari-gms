<?php

namespace App\Filament\Pages;

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Cases\ListTranslationQueue;
use App\Actions\Cases\SubmitTranslation;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Models\StaffUser;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use LogicException;

/**
 * Translation requests (screen C03, the Translation requests tab; issue
 * #542; A19; Q66), over ListTranslationQueue and SubmitTranslation
 * (#196). A translator reads the open requests in the languages they
 * translate, oldest first: the citizen's text alone, never the case. They
 * write the translation themselves; nothing here suggests one.
 */
final class TranslationRequestsPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    /** Who opens the page (cases.translation_queue). */
    public const ROLES = ['translator'];

    public const REFUSALS = [CaseNotFound::class, TransitionRefused::class, TransitionNotAllowed::class];

    protected string $view = 'filament.pages.translation-requests';

    protected static ?string $slug = 'translation-requests';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-language';

    protected static ?int $navigationSort = 6;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(AdminPanelAccess::class)->hasAny($user, self::ROLES);
    }

    public static function getNavigationLabel(): string
    {
        return __('Translation requests');
    }

    public function getTitle(): string
    {
        return __('Translation requests');
    }

    /**
     * The open requests in the person's languages, oldest first, keyed by
     * id, ready to show.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $languages = CasePage::languages();
        $rows = [];
        foreach (app(ListTranslationQueue::class)->handle($this->user()) as $request) {
            $rows[$request['request_id']] = $request + [
                'from' => $languages[$request['source_language']] ?? $request['source_language'],
                'into' => $languages[$request['target_locale']] ?? $request['target_locale'],
                'asked' => MyWorkPage::time($request['requested_at']),
            ];
        }

        return $rows;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No text waits for a translation in your languages'))
            ->columns([
                TextColumn::make('body')->label(__('Text'))->wrap(),
                TextColumn::make('from')->label(__('From')),
                TextColumn::make('into')->label(__('Into')),
                TextColumn::make('asked')->label(__('Asked')),
            ])
            ->recordActions([
                Action::make('translate')
                    ->label(__('Translate'))
                    ->icon('heroicon-o-language')
                    ->modalDescription(fn (array $record): string => __('Translate the text into :language yourself. It shows beside the original, which never changes; you cannot change it once sent.', [
                        'language' => is_string($record['into'] ?? null) ? $record['into'] : '',
                    ]))
                    ->schema(fn (array $record): array => [
                        TextEntry::make('original')->label(__('The text to translate'))->state(is_string($record['body'] ?? null) ? $record['body'] : ''),
                        Textarea::make('text')->label(__('Translation'))->required()->maxLength(20000)->rows(6),
                    ])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, fn (): bool => app(SubmitTranslation::class)->handle(
                        $this->user(), self::text($record, 'request_id'), self::text($data, 'text'), StaffAddress::current(),
                    ) !== '', self::REFUSALS)),
            ]);
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();
        if (! $user instanceof StaffUser) {
            throw new LogicException('The translation requests page needs a signed-in staff user.');
        }

        return $user;
    }
}
