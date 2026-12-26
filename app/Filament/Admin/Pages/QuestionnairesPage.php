<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Config\CreateQuestionnaire;
use App\Actions\Config\ListQuestionnaires;
use App\Actions\Config\PublishQuestionnaire;
use App\Actions\Config\ReadQuestionnaireSchema;
use App\Actions\Config\SaveQuestionnaireDraft;
use App\Actions\Translation\ManageQuestionnaireTexts;
use App\Domain\Config\NoQuestionnaireDraft;
use App\Domain\Config\QuestionnaireChangeRefused;
use App\Domain\Config\QuestionnaireKeyTaken;
use App\Domain\Config\QuestionnaireNotFound;
use App\Filament\Admin\Pages\Concerns\ContentOwnersOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * D04, the questionnaire builder (staff-console-map.md §5; Q95; issue
 * #436), over ListQuestionnaires, CreateQuestionnaire,
 * SaveQuestionnaireDraft and PublishQuestionnaire (#256). A content owner
 * makes a questionnaire with its first draft, edits the draft (or starts
 * the next version from the newest one) as a list of fields, and
 * publishes it. The database checks every schema and names the field at
 * fault. A published version never changes; cases keep the version they
 * were filed with. Labels are English; the D14 editor translates them
 * (#258).
 */
final class QuestionnairesPage extends Page implements HasTable
{
    use ContentOwnersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [QuestionnaireChangeRefused::class, QuestionnaireKeyTaken::class, QuestionnaireNotFound::class, NoQuestionnaireDraft::class];

    public const TYPES = ['text', 'choice', 'date', 'yes_no', 'office'];

    /** The preview's languages, in the prototype's order (issue #1235). */
    public const LOCALES = ['en', 'am', 'om', 'har'];

    protected string $view = 'filament.admin.pages.questionnaires';

    protected static ?string $slug = 'questionnaires';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Case configuration';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    /** The questionnaire the preview shows (D04 prototype; issue #1235): set only by chooseQuestionnaire. */
    #[Locked]
    public string $questionnaire = '';

    /** The language the preview shows: set only by chooseLocale. */
    #[Locked]
    public string $locale = 'en';

    /** @var ?array<string, array<string, mixed>> read once per request */
    private ?array $rows = null;

    /** The menu's name for it, as in the Gate D prototype; the page keeps its title (issue #1172). */
    public static function getNavigationLabel(): string
    {
        return __('Form builder');
    }

    public function getTitle(): string
    {
        return __('Questionnaires');
    }

    /** The preview opens on the first questionnaire, in English. */
    public function mount(): void
    {
        $this->questionnaire = (string) array_key_first($this->rows());
    }

    public function chooseQuestionnaire(string $id): void
    {
        if (array_key_exists($id, $this->rows())) {
            $this->questionnaire = $id;
        }
    }

    public function chooseLocale(string $locale): void
    {
        if (in_array($locale, self::LOCALES, true)) {
            $this->locale = $locale;
        }
    }

    /** Filament reads the rows again after an action, in the same request: so are the questionnaires. */
    public function flushCachedTableRecords(): void
    {
        $this->rows = null;
        $this->cachedTableRecords = null;
    }

    /**
     * The preview above the table (D04 prototype; issue #1235): the
     * newest version of the chosen questionnaire (its draft when it has
     * one), each question in the chosen language as citizens would read it
     * (the approved translation, else English), its type and when it is
     * shown, and how many of its texts each language has approved.
     *
     * @return ?array{name: string, version: int, status: string, fields: list<array{label: string, lang: string, translated: bool, meta: string, options: list<array{label: string, lang: string}>}>, languages: list<array{code: string, approved: int, total: int}>, total: int}
     */
    public function preview(): ?array
    {
        $row = $this->rows()[$this->questionnaire] ?? null;
        /** @var list<array{id: string, version: int, status: string}> $versions */
        $versions = is_array($row['versions'] ?? null) ? $row['versions'] : [];
        if ($row === null || $versions === []) {
            return null;
        }
        $newest = $versions[0];
        $schema = $this->schema($row);
        $user = StepUpCode::user();
        $texts = app(ManageQuestionnaireTexts::class);

        $approved = [];
        $languages = [];
        $total = 0;
        foreach (self::LOCALES as $locale) {
            if ($locale === 'en') {
                continue;
            }
            $states = $texts->states($user, $newest['id'], $locale);
            $total = count($states);
            $count = 0;
            foreach ($states as $state) {
                if ($state['state'] === 'approved' && $state['text'] !== null) {
                    $approved[$locale][$state['key']] = $state['text'];
                    $count++;
                }
            }
            $languages[] = ['code' => $locale, 'approved' => $count, 'total' => $total];
        }

        $say = function (string $key, string $english) use ($approved): array {
            $text = $approved[$this->locale][$key] ?? null;

            return $text === null ? ['label' => $english, 'lang' => 'en', 'translated' => $this->locale === 'en'] : ['label' => $text, 'lang' => $this->locale, 'translated' => true];
        };
        $labels = [];
        $options = [];
        foreach ($schema['fields'] ?? [] as $field) {
            $key = is_string($field['key'] ?? null) ? $field['key'] : '';
            $labels[$key] = is_string($field['label'] ?? null) ? $field['label'] : '';
            foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $option) {
                if (is_array($option) && is_string($option['key'] ?? null)) {
                    $options[$key][$option['key']] = is_string($option['label'] ?? null) ? $option['label'] : $option['key'];
                }
            }
        }

        $fields = [];
        foreach ($schema['fields'] ?? [] as $field) {
            $key = is_string($field['key'] ?? null) ? $field['key'] : '';
            $type = is_string($field['type'] ?? null) ? $field['type'] : '';
            $meta = [self::types()[$type] ?? $type];
            if (($field['required'] ?? false) === true) {
                $meta[] = __('an answer is needed');
            }
            $showIf = is_array($field['show_if'] ?? null) ? $field['show_if'] : null;
            if ($showIf !== null && is_string($showIf['field'] ?? null)) {
                $equals = $showIf['equals'] ?? null;
                $meta[] = __('shown when “:question” is :answer', [
                    'question' => $labels[$showIf['field']] ?? $showIf['field'],
                    'answer' => is_bool($equals) ? ($equals ? __('Yes') : __('No')) : ($options[$showIf['field']][(string) $equals] ?? (string) $equals),
                ]);
            }
            $choices = [];
            foreach ($options[$key] ?? [] as $optionKey => $english) {
                $said = $say($key.'.option.'.$optionKey, $english);
                $choices[] = ['label' => $said['label'], 'lang' => $said['lang']];
            }
            $fields[] = $say($key.'.label', $labels[$key]) + ['meta' => implode(' · ', $meta), 'options' => $choices];
        }

        return [
            'name' => is_string($row['name'] ?? null) ? $row['name'] : '',
            'version' => $newest['version'],
            'status' => self::statuses()[$newest['status']] ?? $newest['status'],
            'fields' => $fields,
            'languages' => $languages,
            'total' => $total,
        ];
    }

    /**
     * Keyed by id, by key.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }
        $rows = [];
        foreach (app(ListQuestionnaires::class)->handle(StepUpCode::user()) as $questionnaire) {
            $versions = [];
            foreach (array_reverse($questionnaire['versions']) as $version) {
                $versions[] = 'v'.$version['version'].' '.(self::statuses()[$version['status']] ?? $version['status']);
            }
            $rows[$questionnaire['id']] = $questionnaire + [
                'version_line' => implode(' · ', $versions),
                'has_draft' => in_array('draft', array_column($questionnaire['versions'], 'status'), true),
            ];
        }

        return $this->rows = $rows;
    }

    /** @return array<string, string> */
    public static function types(): array
    {
        return ['text' => __('Text'), 'choice' => __('Choice'), 'date' => __('Date'), 'yes_no' => __('Yes or no'), 'office' => __('Office')];
    }

    /** @return array<string, string> */
    private static function statuses(): array
    {
        return ['draft' => __('draft'), 'published' => __('published'), 'retired' => __('retired')];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label(__('Make a questionnaire'))
                ->icon('heroicon-o-plus')
                ->modalWidth('4xl')
                ->modalDescription(__('The key never changes once it is saved. This saves a first draft; publish it when it is ready.'))
                ->schema([
                    TextInput::make('key')->label(__('Key'))->required()->minLength(2)->maxLength(63)
                        ->regex('/^[a-z][a-z0-9_]+$/')->helperText(__('Lowercase letters, digits and underscores, for example land_questions.')),
                    TextInput::make('name')->label(__('Name (English)'))->required()->minLength(2)->maxLength(160),
                    self::fieldList(),
                ])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(CreateQuestionnaire::class)->handle(
                    StepUpCode::user(), self::text($data, 'key') ?? '', self::text($data, 'name') ?? '', self::toSchema($data), StaffAddress::current(),
                ) !== '', self::REFUSALS)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No questionnaire yet.'))
            ->columns([
                TextColumn::make('key')->label(__('Key'))->fontFamily('mono'),
                TextColumn::make('name')->label(__('Name'))->wrap(),
                TextColumn::make('version_line')->label(__('Versions'))->wrap(),
                TextColumn::make('category_keys')->label(__('Asked in'))->listWithLineBreaks()->placeholder('—'),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(__('Edit the questions'))
                    ->icon('heroicon-o-pencil-square')
                    ->modalWidth('4xl')
                    ->modalDescription(__('Saving changes the draft, or starts the next version from the newest one. A published version never changes, and cases keep the version they were filed with.'))
                    ->fillForm(fn (array $record): array => ['fields' => self::toForm($this->schema($record))])
                    ->schema([self::fieldList()])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $schema = self::toSchema($data);
                        if ($schema === self::toSchema(['fields' => self::toForm($this->schema($record))])) {
                            return false;
                        }
                        app(SaveQuestionnaireDraft::class)->handle(StepUpCode::user(), self::text($record, 'id') ?? '', $schema, StaffAddress::current());

                        return true;
                    }, self::REFUSALS)),
                Action::make('publish')
                    ->label(__('Publish the draft'))
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (array $record): bool => ($record['has_draft'] ?? false) === true)
                    ->requiresConfirmation()
                    ->modalDescription(__('Citizens then answer the draft. The version it replaces is retired, and cases filed with that version keep it.'))
                    ->action(fn (array $record, Action $action) => ConsoleChange::run($action, fn (): bool => app(PublishQuestionnaire::class)->handle(
                        StepUpCode::user(), self::text($record, 'id') ?? '', StaffAddress::current(),
                    ) !== '', self::REFUSALS)),
            ]);
    }

    /** The list of fields a create and an edit share. */
    private static function fieldList(): Repeater
    {
        return Repeater::make('fields')->label(__('Fields'))->required()->minItems(1)->maxItems(50)
            ->collapsible()
            ->itemLabel(fn (array $state): ?string => is_string($state['label'] ?? null) ? $state['label'] : null)
            ->schema([
                TextInput::make('key')->label(__('Key'))->required()->maxLength(40)->regex('/^[a-z][a-z0-9_]*$/'),
                Select::make('type')->label(__('Type'))->required()->options(self::types())->live(),
                TextInput::make('label')->label(__('Question (English)'))->required()->maxLength(200),
                TextInput::make('help')->label(__('Help (optional)'))->maxLength(500),
                Toggle::make('required')->label(__('An answer is needed')),
                Repeater::make('options')->label(__('Options'))
                    ->visible(fn (Get $get): bool => $get('type') === 'choice')
                    ->minItems(2)->maxItems(30)
                    ->schema([
                        TextInput::make('key')->label(__('Key'))->required()->maxLength(40)->regex('/^[a-z][a-z0-9_]*$/'),
                        TextInput::make('label')->label(__('Option (English)'))->required()->maxLength(200),
                    ]),
                TextInput::make('show_if_field')->label(__('Show only when field (optional)'))->maxLength(40)
                    ->helperText(__('The key of an earlier yes-or-no or choice field.')),
                TextInput::make('show_if_equals')->label(__('has the answer'))->maxLength(40)
                    ->helperText(__('yes or no for a yes-or-no field, or an option key for a choice.')),
            ]);
    }

    /**
     * The form's list of fields as a schema for the database to check.
     *
     * @param  array<string, mixed>  $data
     * @return array{fields: list<array<string, mixed>>}
     */
    public static function toSchema(array $data): array
    {
        $fields = [];
        $types = [];
        foreach (is_array($data['fields'] ?? null) ? $data['fields'] : [] as $item) {
            $item = is_array($item) ? $item : [];
            $field = ['key' => self::text($item, 'key') ?? '', 'type' => self::text($item, 'type') ?? '', 'label' => self::text($item, 'label') ?? ''];
            if (($help = self::text($item, 'help')) !== null) {
                $field['help'] = $help;
            }
            if (($item['required'] ?? false) === true) {
                $field['required'] = true;
            }
            if ($field['type'] === 'choice') {
                $field['options'] = [];
                foreach (is_array($item['options'] ?? null) ? $item['options'] : [] as $option) {
                    $option = is_array($option) ? $option : [];
                    $field['options'][] = ['key' => self::text($option, 'key') ?? '', 'label' => self::text($option, 'label') ?? ''];
                }
            }
            if (($on = self::text($item, 'show_if_field')) !== null) {
                $equals = self::text($item, 'show_if_equals') ?? '';
                $field['show_if'] = ['field' => $on, 'equals' => ($types[$on] ?? null) === 'yes_no' && in_array($equals, ['yes', 'no'], true) ? $equals === 'yes' : $equals];
            }
            $types[$field['key']] = $field['type'];
            $fields[] = $field;
        }

        return ['fields' => $fields];
    }

    /**
     * A stored schema as the form's list of fields.
     *
     * @param  ?array{fields: list<array<string, mixed>>}  $schema
     * @return list<array<string, mixed>>
     */
    public static function toForm(?array $schema): array
    {
        $items = [];
        foreach ($schema['fields'] ?? [] as $field) {
            $showIf = is_array($field['show_if'] ?? null) ? $field['show_if'] : [];
            $equals = $showIf['equals'] ?? null;
            $items[] = [
                'key' => $field['key'] ?? null, 'type' => $field['type'] ?? null, 'label' => $field['label'] ?? null,
                'help' => $field['help'] ?? null, 'required' => ($field['required'] ?? false) === true,
                'options' => is_array($field['options'] ?? null) ? array_values($field['options']) : [],
                'show_if_field' => $showIf['field'] ?? null,
                'show_if_equals' => is_bool($equals) ? ($equals ? 'yes' : 'no') : $equals,
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return ?array{fields: list<array<string, mixed>>}
     */
    private function schema(array $record): ?array
    {
        return app(ReadQuestionnaireSchema::class)->handle(StepUpCode::user(), self::text($record, 'id') ?? '');
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
