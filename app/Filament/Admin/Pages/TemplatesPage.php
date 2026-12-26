<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Messaging\ManageMessageTemplates;
use App\Actions\Messaging\TemplateDesk;
use App\Domain\Messaging\NoTemplateDraft;
use App\Domain\Messaging\TemplateChangeRefused;
use App\Domain\Messaging\TemplateProblem;
use App\Domain\Messaging\TemplateRefused;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Models\StaffUser;
use App\Support\Messaging\TemplateLinter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * D08, the outside message and letter texts (staff-console-map.md §5, §7;
 * notifications.md §5.1, §5.2; Q99; issue #438), over TemplateDesk and
 * ManageMessageTemplates (#264). A translator or language reviewer for a
 * locale, or a content owner for English, saves a draft; a different
 * language reviewer for the locale approves it. The linter runs on both,
 * and the database checks the roles and the variables. The text in force
 * is the approved one, else the language file's, down the fallback chain.
 */
final class TemplatesPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [TemplateRefused::class, TemplateChangeRefused::class, NoTemplateDraft::class];

    protected string $view = 'filament.admin.pages.templates';

    protected static ?string $slug = 'templates';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Content & channels';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-bottom-center-text';

    /** The template the editor view shows (D08 prototype; issue #1235): set only by chooseTemplate. */
    #[Locked]
    public string $template = '';

    /** The language the editor view shows: set only by chooseLocale. */
    #[Locked]
    public string $locale = 'en';

    /** @var ?array{save: list<string>, approve: list<string>} read once per request */
    private ?array $abilities = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(AdminPanelAccess::class)->hasAny($user, ['content_owner', 'translator', 'language_reviewer']);
    }

    /** The menu's name for it, as in the Gate D prototype; the page keeps its title (issue #1172). */
    public static function getNavigationLabel(): string
    {
        return __('Templates');
    }

    public function getTitle(): string
    {
        return __('Message templates');
    }

    /** The editor view opens on the first template, in the first language the person may write in. */
    public function mount(): void
    {
        $this->template = self::templates()[0];
        $this->locale = $this->abilities()['save'][0] ?? 'en';
    }

    public function chooseTemplate(string $template): void
    {
        if (in_array($template, self::templates(), true)) {
            $this->template = $template;
        }
    }

    public function chooseLocale(string $locale): void
    {
        if (in_array($locale, TemplateDesk::LOCALES, true)) {
            $this->locale = $locale;
        }
    }

    /** @return non-empty-list<string> every template, sorted, as the table lists them */
    public static function templates(): array
    {
        $templates = array_keys(TemplateLinter::VARIABLES);
        sort($templates);

        return $templates;
    }

    /**
     * The editor view above the table (D08 prototype; issue #1235): the
     * chosen text in force and where it comes from, its draft, the
     * variables it may use, and what the notice rules find in the draft,
     * else in the text in force. Saving and approving stay in the table.
     *
     * @return array{template: string, locale: string, in_force: string, source: string, draft: ?string, draft_note: ?string, checked: ''|'draft'|'in_force', variables: list<string>, problems: list<string>, letter: bool}
     */
    public function editor(): array
    {
        $row = $this->rows()[$this->template.':'.$this->locale] ?? null;
        $inForce = is_string($row['in_force'] ?? null) ? $row['in_force'] : '';
        $draft = is_string($row['draft_text'] ?? null) ? $row['draft_text'] : null;
        $checked = $draft ?? ($row !== null && $row['in_force_locale'] === $this->locale ? $inForce : '');
        $problems = $checked === '' ? [] : array_map(
            fn (array $found): string => self::problem($found['problem'], $found['detail']),
            app(TemplateDesk::class)->lint(StepUpCode::user(), $this->template, $this->locale, $checked),
        );

        return [
            'template' => $this->template,
            'locale' => $this->locale,
            'in_force' => $inForce,
            'source' => is_string($row['source'] ?? null) ? $row['source'] : '',
            'draft' => $draft,
            'draft_note' => is_string($row['draft_note'] ?? null) ? $row['draft_note'] : null,
            'checked' => match (true) {
                $draft !== null => 'draft',
                $checked !== '' => 'in_force',
                default => '',
            },
            'variables' => array_map(fn (string $v): string => ':'.$v, TemplateLinter::VARIABLES[$this->template]),
            'problems' => $problems,
            'letter' => TemplateLinter::isLetter($this->template),
        ];
    }

    /** What the linter found, in words. */
    public static function problem(TemplateProblem $problem, string $detail): string
    {
        return match ($problem) {
            TemplateProblem::UnknownVariable => __('A variable this text may not use: :detail', ['detail' => $detail]),
            TemplateProblem::TooLong => __('Too long for its SMS with the longest values (:detail)', ['detail' => $detail]),
            TemplateProblem::NotGsm => __('Characters that turn the SMS into Unicode: :detail', ['detail' => $detail]),
            TemplateProblem::DeniedWord => __('A name or word a notice never carries: :detail', ['detail' => $detail]),
            TemplateProblem::PlaceholdersDiffer => __('Not the same variables as the English: :detail', ['detail' => $detail]),
            TemplateProblem::BadAlias => __('A keyword that is not one word of 2 to 20 letters: :detail', ['detail' => $detail]),
            TemplateProblem::AliasTaken => __('A keyword already taken: :detail', ['detail' => $detail]),
            TemplateProblem::WebAddress => __('A web address of its own, where only the site variable may give one: :detail', ['detail' => $detail]),
        };
    }

    /**
     * Keyed by "template:locale", by template, then locale.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(TemplateDesk::class)->rows(StepUpCode::user()) as $row) {
            $rows[$row['template'].':'.$row['locale']] = $row + [
                'variable_list' => $row['variables'] === [] ? null : implode(' ', array_map(fn (string $v): string => ':'.$v, $row['variables'])),
                'source' => match (true) {
                    $row['in_force_locale'] !== $row['locale'] => __('Falls back to :locale', ['locale' => $row['in_force_locale']]),
                    $row['approved_version'] !== null => __('Approved, version :version', ['version' => $row['approved_version']]),
                    default => __('Language file'),
                },
                'draft_note' => $row['draft_version'] === null ? null : __('Version :version', ['version' => $row['draft_version']]).($row['draft_mine'] ? ' · '.__('saved by you') : ''),
            ];
        }

        return $rows;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('template')->label(__('Template'))->fontFamily('mono'),
                TextColumn::make('locale')->label(__('Language'))->badge(),
                TextColumn::make('variable_list')->label(__('Variables'))->fontFamily('mono')->placeholder('—'),
                TextColumn::make('in_force')->label(__('In force'))->wrap()->description(fn (array $record): string => (string) $record['source']),
                TextColumn::make('draft_text')->label(__('Draft'))->wrap()->placeholder('—')
                    ->description(fn (array $record): ?string => is_string($record['draft_note'] ?? null) ? $record['draft_note'] : null),
            ])
            ->recordActions([
                Action::make('saveDraft')
                    ->label(__('Save a draft'))
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (array $record): bool => in_array($record['locale'], $this->abilities()['save'], true))
                    ->modalDescription(fn (array $record): string => $record['variables'] === []
                        ? __('This text has no variables. A different language reviewer approves the draft before it is used.')
                        : __('Keep each variable as it is: :variables. A different language reviewer approves the draft before it is used.', ['variables' => $record['variable_list']]))
                    ->fillForm(fn (array $record): array => ['text' => $record['draft_text'] ?? ($record['in_force_locale'] === $record['locale'] ? $record['in_force'] : null)])
                    ->schema([Textarea::make('text')->label(__('Text'))->required()->maxLength(500)->rows(4)])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $text = is_string($data['text'] ?? null) ? trim($data['text']) : '';
                        if ($text === ($record['draft_text'] ?? ($record['approved_version'] !== null ? $record['in_force'] : null))) {
                            return false;
                        }
                        app(ManageMessageTemplates::class)->save(StepUpCode::user(), $record['template'], $record['locale'], $text, StaffAddress::current());

                        return true;
                    }, self::REFUSALS)),
                Action::make('approve')
                    ->label(__('Approve the draft'))
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (array $record): bool => $record['draft_version'] !== null && ! $record['draft_mine']
                        && in_array($record['locale'], $this->abilities()['approve'], true))
                    ->requiresConfirmation()
                    ->modalDescription(fn (array $record): string => __('This text is then used, and the version before it is retired: :text', ['text' => $record['draft_text']]))
                    ->action(fn (array $record, Action $action) => ConsoleChange::run($action, fn (): bool => app(ManageMessageTemplates::class)->approve(
                        StepUpCode::user(), $record['template'], $record['locale'], StaffAddress::current(),
                    ) !== '', self::REFUSALS)),
            ]);
    }

    /** @return array{save: list<string>, approve: list<string>} */
    private function abilities(): array
    {
        return $this->abilities ??= app(TemplateDesk::class)->abilities(StepUpCode::user());
    }
}
