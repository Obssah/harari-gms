<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Cases\CorrectiveActions;
use App\Actions\Cases\RootCauseRollUp;
use App\Actions\Config\RootCauseList;
use App\Domain\Cases\CorrectiveActionNotFound;
use App\Domain\Cases\CorrectiveActionRefused;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Models\StaffUser;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use LogicException;
use UnitEnum;

/**
 * C16, corrective actions, part a (staff-console-map.md C16,
 * TrackCorrectiveAction; FM-082; issue #516; Q115), over
 * CorrectiveActions (#309). The actions of the offices the person's scope
 * covers, open ones first, soonest due; the cases each one answers; and,
 * for a supervisor or office head, opening an action for a root cause
 * with an owner who works for the office and a due date. Part b (issue
 * #518): the manager of an open action changes its owner or due date, or
 * closes it as done or dropped with an outcome.
 *
 * As the prototype's C16 (issue #1210; staff-console-map.md §30): a
 * roll-up above the table, one row per root cause, with the cases whose
 * current root cause it is (only those the person may see), their lead
 * offices, and the corrective action for it, open ones first, with its
 * owner and status. The table and its actions stay.
 */
final class CorrectiveActionsPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    /** Who opens the page (staff-console-map.md C16). */
    public const ROLES = ['case_officer', 'supervisor', 'office_head'];

    /** Who opens and manages actions, as cases.corrective_action_manager. */
    public const MANAGERS = ['supervisor', 'office_head'];

    public const REFUSALS = [CorrectiveActionRefused::class, CorrectiveActionNotFound::class];

    protected string $view = 'filament.pages.corrective-actions';

    /** @var array<string, string>|null the offices the person manages, for this request */
    private ?array $managed = null;

    protected static ?string $slug = 'corrective-actions';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Oversight';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-wrench-screwdriver';

    protected static ?int $navigationSort = 3;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, self::ROLES);
    }

    /** The menu's name for it, as in the Gate D prototype; the page keeps its title (issue #1172). */
    public static function getNavigationLabel(): string
    {
        return __('Root causes');
    }

    public function getTitle(): string
    {
        return __('Corrective actions');
    }

    /**
     * The actions, keyed by id, ready to show.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $actions = app(CorrectiveActions::class)->list($this->user());
        $names = StaffUser::query()->whereIn('id', array_unique(array_column($actions, 'owner_id')))->pluck('name', 'id')->all();

        $rows = [];
        foreach ($actions as $action) {
            $rows[$action['id']] = $action + [
                'owner_name' => $names[$action['owner_id']] ?? __('A staff member'),
                'status_text' => self::status($action['status'], $action['overdue']),
            ];
        }

        return $rows;
    }

    /**
     * The roll-up above the table (issue #1210): each root cause that is the
     * current one of a case the person sees, the most cases first, then each
     * other root cause with an action at an office they cover. The action
     * named is the first in the table's order (open ones first, soonest
     * due), with how many more there are.
     *
     * @return list<array{label: string, cases: int, offices: string, action: ?string, more: int, owner: ?string, status: ?string, color: string}>
     */
    public function rollUp(): array
    {
        $actions = [];
        foreach ($this->rows() as $row) {
            $actions[self::text($row, 'root_cause_code')][] = $row;
        }

        $rows = [];
        foreach (app(RootCauseRollUp::class)->handle($this->user()) as $cause) {
            $rows[] = self::rollUpRow($cause['label'], $cause['cases'], $cause['offices'], $cause['without_office'], $actions[$cause['code']] ?? []);
            unset($actions[$cause['code']]);
        }
        foreach ($actions as $forCause) {
            $rows[] = self::rollUpRow(self::text($forCause[0], 'root_cause_label'), 0, [], 0, $forCause);
        }

        return $rows;
    }

    /**
     * @param  list<string>  $offices
     * @param  list<array<string, mixed>>  $actions  in the table's order
     * @return array{label: string, cases: int, offices: string, action: ?string, more: int, owner: ?string, status: ?string, color: string}
     */
    private static function rollUpRow(string $label, int $cases, array $offices, int $withoutOffice, array $actions): array
    {
        $places = $offices;
        if ($withoutOffice > 0) {
            $places[] = trans_choice('one case with no lead office yet|:count cases with no lead office yet', $withoutOffice);
        }
        $first = $actions[0] ?? null;

        return [
            'label' => $label,
            'cases' => $cases,
            'offices' => $places === [] ? '' : implode(', ', $places),
            'action' => $first === null ? null : self::text($first, 'title'),
            'more' => max(0, count($actions) - 1),
            'owner' => $first === null ? null : self::text($first, 'owner_name'),
            'status' => $first === null ? null : self::text($first, 'status_text'),
            'color' => $first === null ? 'gray' : self::statusColor(self::text($first, 'status'), ($first['overdue'] ?? false) === true),
        ];
    }

    /** An action's status colour: open amber, overdue red, done green, dropped grey. */
    public static function statusColor(string $status, bool $overdue): string
    {
        return match (true) {
            $status === 'open' && $overdue => 'danger',
            $status === 'open' => 'warning',
            $status === 'done' => 'success',
            default => 'gray',
        };
    }

    /**
     * How an action closes (CorrectiveActions::CLOSED_AS), as staff read it.
     *
     * @return array<string, string>
     */
    public static function closedAs(): array
    {
        return ['done' => __('Done'), 'dropped' => __('Dropped')];
    }

    /** An action's status as staff read it: open, overdue, done or dropped. */
    public static function status(string $status, bool $overdue): string
    {
        return match (true) {
            $status === 'open' && $overdue => __('Overdue'),
            $status === 'open' => __('Open'),
            $status === 'done' => __('Done'),
            default => __('Dropped'),
        };
    }

    /**
     * The cases an action answers, most recently linked first, ready to show.
     *
     * @return list<array{reference: string, url: string, by: string}>
     */
    public function cases(string $actionId): array
    {
        $links = app(CorrectiveActions::class)->cases($this->user(), $actionId);
        $names = StaffUser::query()->whereIn('id', array_unique(array_column($links, 'linked_by')))->pluck('name', 'id')->all();

        return array_map(fn (array $link): array => [
            'reference' => $link['reference'],
            'url' => CasePage::urlFor($link['case_id']),
            'by' => __('Linked by :name, :at', ['name' => $names[$link['linked_by']] ?? __('A staff member'), 'at' => MyWorkPage::time($link['linked_at'])]),
        ], $links);
    }

    /**
     * The active offices whose actions the person manages, id => name.
     *
     * @return array<string, string>
     */
    private function offices(): array
    {
        return $this->managed ??= app(CorrectiveActions::class)->offices($this->user());
    }

    /**
     * Whether the person manages the row's action while it is open: a
     * supervisor or office head of its office.
     *
     * @param  array<string, mixed>  $record
     */
    private function manages(array $record): bool
    {
        return ($record['status'] ?? null) === 'open'
            && is_string($record['office_id'] ?? null)
            && array_key_exists($record['office_id'], $this->offices());
    }

    /**
     * Who may own an action of the office, id => name; none for an office
     * the person does not manage.
     *
     * @return array<string, string>
     */
    private function owners(string $officeId): array
    {
        try {
            return app(CorrectiveActions::class)->owners($this->user(), $officeId);
        } catch (CorrectiveActionRefused|CorrectiveActionNotFound) {
            return [];
        }
    }

    /**
     * The active root causes, code => label.
     *
     * @return array<string, string>
     */
    private function rootCauses(): array
    {
        return array_column(app(RootCauseList::class)->list($this->user(), true), 'label', 'code');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('open_action')
                ->label(__('Open a corrective action'))
                ->icon('heroicon-o-plus')
                ->modalDescription(__('For a root cause found in cases, at an office you manage. The office, the root cause and the texts never change once opened; the owner and the due date can.'))
                ->visible(fn (): bool => $this->offices() !== [])
                ->schema([
                    Select::make('office')->label(__('Office'))->options(fn (): array => $this->offices())->required()->live(),
                    Select::make('root_cause')->label(__('Root cause'))->options(fn (): array => $this->rootCauses())->required(),
                    TextInput::make('title')->label(__('Title'))->required()->minLength(5)->maxLength(200),
                    Textarea::make('details')->label(__('What will be done'))->required()->minLength(10)->maxLength(2000)->rows(4),
                    Select::make('owner')->label(__('Owner'))->options(fn (Get $get): array => $this->owners(is_string($get('office')) ? $get('office') : ''))->required(),
                    DatePicker::make('due')->label(__('Due on'))->required()->native(false)->format('Y-m-d')
                        ->minDate(fn (): string => CarbonImmutable::now('Africa/Addis_Ababa')->toDateString()),
                ])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, fn (): bool => app(CorrectiveActions::class)->open(
                    $this->user(), self::text($data, 'office'), self::text($data, 'root_cause'), self::text($data, 'title'),
                    self::text($data, 'details'), self::text($data, 'owner'), self::text($data, 'due'), StaffAddress::current(),
                ) !== '', self::REFUSALS)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No corrective actions yet'))
            ->columns([
                TextColumn::make('title')->label(__('Action'))->wrap()
                    ->description(fn (array $record): string => is_string($record['root_cause_label'] ?? null) ? $record['root_cause_label'] : ''),
                TextColumn::make('office_name')->label(__('Office')),
                TextColumn::make('owner_name')->label(__('Owner')),
                TextColumn::make('due_on')->label(__('Due on')),
                TextColumn::make('status_text')->label(__('Status')),
                TextColumn::make('cases')->label(__('Cases')),
            ])
            ->recordActions([
                Action::make('change_action')
                    ->label(__('Change the owner or due date'))
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (array $record): bool => $this->manages($record))
                    ->fillForm(fn (array $record): array => ['owner' => $record['owner_id'] ?? null, 'due' => $record['due_on'] ?? null])
                    ->schema(fn (array $record): array => [
                        Select::make('owner')->label(__('Owner'))->options($this->owners(self::text($record, 'office_id')))->required(),
                        DatePicker::make('due')->label(__('Due on'))->required()->native(false)->format('Y-m-d')
                            ->minDate(fn (): string => CarbonImmutable::now('Africa/Addis_Ababa')->toDateString()),
                    ])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $owner = self::text($data, 'owner') === self::text($record, 'owner_id') ? null : self::text($data, 'owner');
                        $due = self::text($data, 'due') === self::text($record, 'due_on') ? null : self::text($data, 'due');
                        if ($owner === null && $due === null) {
                            return false;
                        }
                        app(CorrectiveActions::class)->change($this->user(), self::text($record, 'id'), $owner, $due, StaffAddress::current());

                        return true;
                    }, self::REFUSALS)),
                Action::make('close_action')
                    ->label(__('Close the action'))
                    ->icon('heroicon-o-check-circle')
                    ->color('danger')
                    ->visible(fn (array $record): bool => $this->manages($record))
                    ->modalDescription(__('Closing is final. The action stays in the list with its outcome, and no case can be linked to it any more.'))
                    ->schema([
                        Select::make('closed_as')->label(__('Closed as'))->options(self::closedAs())->required(),
                        Textarea::make('outcome')->label(__('Outcome'))->required()->minLength(10)->maxLength(2000)->rows(4),
                    ])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        app(CorrectiveActions::class)->close($this->user(), self::text($record, 'id'), self::text($data, 'closed_as'), self::text($data, 'outcome'), StaffAddress::current());

                        return true;
                    }, self::REFUSALS)),
                Action::make('cases')
                    ->label(__('Cases'))
                    ->icon('heroicon-o-queue-list')
                    ->color('gray')
                    ->modalHeading(fn (array $record): string => is_string($record['title'] ?? null) ? $record['title'] : '')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close'))
                    ->modalContent(fn (array $record) => view('filament.pages.corrective-action-cases', [
                        'details' => is_string($record['details'] ?? null) ? $record['details'] : '',
                        'outcome' => is_string($record['outcome'] ?? null) ? $record['outcome'] : null,
                        'cases' => $this->cases(is_string($record['id'] ?? null) ? $record['id'] : ''),
                    ])),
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
            throw new LogicException('The corrective actions page needs a signed-in staff user.');
        }

        return $user;
    }
}
