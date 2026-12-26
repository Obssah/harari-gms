<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Config\CreateCategory;
use App\Actions\Config\ListCategories;
use App\Actions\Config\ListQuestionnaires;
use App\Actions\Config\UpdateCategory;
use App\Actions\Directory\OrgDirectory;
use App\Actions\Sla\SlaPolicies;
use App\Domain\Config\CategoryChangeRefused;
use App\Domain\Config\CategoryKeyTaken;
use App\Domain\Config\CategoryNotFound;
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
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * D03, the category tree (staff-console-map.md §5; Q94; issue #434), over
 * ListCategories, CreateCategory and UpdateCategory (#254) and the
 * questionnaire list (#256). A content owner adds a category under another
 * one, at most three levels deep, and edits its name, place, routing
 * office, sensitivity, order, questionnaire and whether it is offered. The
 * key never changes. Names are translated in the D14 editor; this page
 * shows each language's state.
 */
final class CategoriesPage extends Page implements HasTable
{
    use ContentOwnersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [CategoryChangeRefused::class, CategoryKeyTaken::class, CategoryNotFound::class];

    /** The deepest level a category may be at. */
    private const LEVELS = 3;

    protected string $view = 'filament.admin.pages.categories';

    protected static ?string $slug = 'categories';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Case configuration';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    /** @var ?list<array{id: string, key: string, parent_id: ?string, depth: int, name: string, routing_office_id: ?string, routing_office_name: ?string, default_sensitivity: string, sort_order: int, active: bool, questionnaire_id: ?string, translations: array<string, string>}> read once per request */
    private ?array $categories = null;

    public static function getNavigationLabel(): string
    {
        return __('Categories');
    }

    public function getTitle(): string
    {
        return __('Categories');
    }

    /**
     * Keyed by id, in tree order.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $questionnaires = $this->questionnaires();
        $versions = $this->questionnaireVersions();
        $policies = app(SlaPolicies::class)->list(StepUpCode::user());
        $rows = [];
        foreach ($this->categories() as $category) {
            $lines = [];
            foreach (ListCategories::LOCALES as $locale) {
                $lines[] = $locale.': '.self::states()[$category['translations'][$locale] ?? 'missing'];
            }
            $rows[$category['id']] = $category + [
                'tree_name' => str_repeat('— ', $category['depth'] - 1).$category['name'],
                'questionnaire' => $category['questionnaire_id'] === null ? null : ($questionnaires[$category['questionnaire_id']] ?? null),
                'translation_lines' => $lines,
                'sla_lines' => self::slaLines($category['id'], $policies),
                'form_version' => $category['questionnaire_id'] === null ? null : ($versions[$category['questionnaire_id']] ?? null),
            ];
        }

        return $rows;
    }

    /** @return array<string, string> */
    public static function sensitivities(): array
    {
        return [
            'normal' => __('Normal'), 'sensitive' => __('Sensitive'),
            'sea_sh' => __('Sexual exploitation, abuse or harassment'), 'senior_official' => __('About a senior official'),
        ];
    }

    /** @return array<string, string> */
    private static function states(): array
    {
        return ['approved' => __('approved'), 'draft' => __('draft'), 'stale' => __('stale'), 'missing' => __('missing')];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add')
                ->label(__('Add a category'))
                ->icon('heroicon-o-plus')
                ->modalDescription(__('The key never changes once it is saved. Write the name in English; its translations are approved in the translation editor.'))
                ->schema([
                    TextInput::make('key')->label(__('Key'))->required()->minLength(2)->maxLength(63)
                        ->regex('/^[a-z][a-z0-9_]+$/')->helperText(__('Lowercase letters, digits and underscores, for example land_and_housing.')),
                    TextInput::make('name')->label(__('Name (English)'))->required()->minLength(2)->maxLength(160),
                    Select::make('parent_id')->label(__('Under (optional)'))->searchable()
                        ->options(fn (): array => $this->parents(null))
                        ->helperText(__('Leave empty for a top-level category. A category is at most three levels deep.')),
                    ...$this->fields(),
                ])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(CreateCategory::class)->handle(
                    StepUpCode::user(), self::text($data, 'key') ?? '', self::text($data, 'name') ?? '', self::text($data, 'parent_id'),
                    self::text($data, 'routing_office_id'), self::text($data, 'default_sensitivity') ?? 'normal', self::order($data),
                ) !== '', self::REFUSALS)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No category yet.'))
            ->columns([
                TextColumn::make('tree_name')->label(__('Name'))->wrap(),
                TextColumn::make('key')->label(__('Key'))->fontFamily('mono'),
                TextColumn::make('routing_office_name')->label(__('Routed to'))->placeholder(__('Triage decides')),
                TextColumn::make('default_sensitivity')->label(__('Sensitivity'))
                    ->formatStateUsing(fn (string $state): string => self::sensitivities()[$state] ?? $state),
                TextColumn::make('sort_order')->label(__('Order')),
                TextColumn::make('questionnaire')->label(__('Questionnaire'))->placeholder('—'),
                TextColumn::make('form_version')->label(__('Form'))->placeholder('—'),
                TextColumn::make('sla_lines')->label(__('SLA policy'))->listWithLineBreaks(),
                TextColumn::make('active')->label(__('Offered'))->badge()
                    ->state(fn (array $record): string => ($record['active'] ?? false) ? __('Active') : __('Not active'))
                    ->color(fn (string $state): string => $state === __('Active') ? 'success' : 'gray'),
                TextColumn::make('translation_lines')->label(__('Translated'))->listWithLineBreaks(),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->fillForm(fn (array $record): array => [
                        'name' => $record['name'] ?? null, 'parent_id' => $record['parent_id'] ?? null,
                        'routing_office_id' => $record['routing_office_id'] ?? null, 'default_sensitivity' => $record['default_sensitivity'] ?? 'normal',
                        'sort_order' => $record['sort_order'] ?? 0, 'questionnaire_id' => $record['questionnaire_id'] ?? null,
                        'active' => $record['active'] ?? false,
                    ])
                    ->modalDescription(__('A changed name needs its translations approved again in the translation editor.'))
                    ->schema(fn (array $record): array => [
                        TextInput::make('name')->label(__('Name (English)'))->required()->minLength(2)->maxLength(160),
                        Select::make('parent_id')->label(__('Under (optional)'))->searchable()
                            ->options(fn (): array => $this->parents(is_string($record['id'] ?? null) ? $record['id'] : null)),
                        ...$this->fields(),
                        Select::make('questionnaire_id')->label(__('Questionnaire (optional)'))
                            ->options(fn (): array => $this->questionnaires()),
                        Toggle::make('active')->label(__('Offer it on the citizen sites')),
                    ])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $changes = [];
                        foreach (['name', 'parent_id', 'routing_office_id', 'default_sensitivity', 'questionnaire_id'] as $field) {
                            $value = self::text($data, $field);
                            if ($value !== ($record[$field] ?? null)) {
                                $changes[$field] = $value;
                            }
                        }
                        $order = self::order($data);
                        if ($order !== ($record['sort_order'] ?? null)) {
                            $changes['sort_order'] = $order;
                        }
                        $active = ($data['active'] ?? false) === true;
                        if ($active !== ($record['active'] ?? false)) {
                            $changes['active'] = $active;
                        }
                        if ($changes === []) {
                            return false;
                        }
                        app(UpdateCategory::class)->handle(StepUpCode::user(), self::text($record, 'id') ?? '', $changes);

                        return true;
                    }, self::REFUSALS)),
            ]);
    }

    /** @return list<Select|TextInput> the fields an add and an edit share, after the name and place */
    private function fields(): array
    {
        return [
            Select::make('routing_office_id')->label(__('Routed to (optional)'))->searchable()
                ->options(fn (): array => $this->offices())
                ->helperText(__('The office a new case in this category goes to. Leave empty for triage to decide.')),
            Select::make('default_sensitivity')->label(__('Sensitivity'))->required()->default('normal')->options(self::sensitivities()),
            TextInput::make('sort_order')->label(__('Order'))->required()->integer()->minValue(0)->maxValue(9999)->default(0)
                ->helperText(__('Lower numbers come first among categories at the same place.')),
        ];
    }

    /**
     * The categories a category may be put under: active ones above the
     * deepest level, never $self or one below it.
     *
     * @return array<string, string>
     */
    private function parents(?string $self): array
    {
        $below = $self === null ? [] : [$self => true];
        $options = [];
        foreach ($this->categories() as $category) {
            if ($category['parent_id'] !== null && isset($below[$category['parent_id']])) {
                $below[$category['id']] = true;
            }
            if (! isset($below[$category['id']]) && $category['active'] && $category['depth'] < self::LEVELS) {
                $options[$category['id']] = str_repeat('— ', $category['depth'] - 1).$category['name'].' ('.$category['key'].')';
            }
        }

        return $options;
    }

    /** @return array<string, string> active offices by id, as "CODE · name" */
    private function offices(): array
    {
        $options = [];
        foreach (app(OrgDirectory::class)->tree(StepUpCode::user()) as $office) {
            if ($office['active']) {
                $options[$office['id']] = $office['code'].' · '.$office['name'];
            }
        }

        return $options;
    }

    /**
     * The SLA policy a category's cases get, standard and urgent: its own,
     * or the region default (D03; issue #1229). A category with no
     * policy of its own takes the default (sla-escalation.md §2.4).
     *
     * @param  list<array{policy_id: string, category_id: ?string, category_key: ?string, priority: string, version_id: string, version: int, numbers: array<string, int>, published_by_name: ?string, published_at: string, reason: ?string}>  $policies
     * @return list<string>
     */
    public static function slaLines(string $categoryId, array $policies): array
    {
        $lines = [];
        foreach (['standard' => __('Standard'), 'urgent' => __('Urgent')] as $priority => $label) {
            $own = array_values(array_filter($policies, fn (array $p): bool => $p['category_id'] === $categoryId && $p['priority'] === $priority))[0] ?? null;
            $default = array_values(array_filter($policies, fn (array $p): bool => $p['category_id'] === null && $p['priority'] === $priority))[0] ?? null;
            $policy = $own ?? $default;
            if ($policy === null) {
                continue;
            }
            $lines[] = __(':priority: :days days, :whose v:version', [
                'priority' => $label,
                'days' => $policy['numbers']['resolution_days'] ?? '—',
                'whose' => $own === null ? __('region default') : __('own policy'),
                'version' => $policy['version'],
            ]);
        }

        return $lines;
    }

    /**
     * Each questionnaire's version in force, by id: the newest published
     * one, and a newer draft when there is one; "Draft only" before the
     * first is published.
     *
     * @return array<string, string>
     */
    private function questionnaireVersions(): array
    {
        $shown = [];
        foreach (app(ListQuestionnaires::class)->handle(StepUpCode::user()) as $questionnaire) {
            $published = array_values(array_filter($questionnaire['versions'], fn (array $v): bool => $v['status'] === 'published'))[0] ?? null;
            $draft = array_values(array_filter($questionnaire['versions'], fn (array $v): bool => $v['status'] === 'draft'))[0] ?? null;
            $shown[$questionnaire['id']] = match (true) {
                $published === null => __('Draft only'),
                $draft !== null && $draft['version'] > $published['version'] => __('v:published, draft v:draft', ['published' => $published['version'], 'draft' => $draft['version']]),
                default => 'v'.$published['version'],
            };
        }

        return $shown;
    }

    /** @return array<string, string> every questionnaire by id, as "key · name", marked when none of its versions is published */
    private function questionnaires(): array
    {
        $options = [];
        foreach (app(ListQuestionnaires::class)->handle(StepUpCode::user()) as $questionnaire) {
            $published = array_filter($questionnaire['versions'], fn (array $v): bool => $v['status'] === 'published') !== [];
            $options[$questionnaire['id']] = $questionnaire['key'].' · '.$questionnaire['name'].($published ? '' : ' '.__('(not published)'));
        }

        return $options;
    }

    /**
     * Filament reads the rows again after an action, in the same request:
     * the categories are read again too, so a change shows at once.
     */
    public function flushCachedTableRecords(): void
    {
        $this->categories = null;
        $this->cachedTableRecords = null;
    }

    /** @return list<array{id: string, key: string, parent_id: ?string, depth: int, name: string, routing_office_id: ?string, routing_office_name: ?string, default_sensitivity: string, sort_order: int, active: bool, questionnaire_id: ?string, translations: array<string, string>}> */
    private function categories(): array
    {
        return $this->categories ??= app(ListCategories::class)->handle(StepUpCode::user());
    }

    /** @param  array<string, mixed>  $data */
    private static function order(array $data): int
    {
        $value = $data['sort_order'] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
