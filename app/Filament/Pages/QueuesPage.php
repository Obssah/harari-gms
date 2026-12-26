<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Cases\ListCaseCategories;
use App\Actions\Cases\ListQueue;
use App\Actions\Cases\ListQueueDeadlines;
use App\Domain\Cases\CaseQueue;
use App\Domain\Cases\QueueNotAllowed;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Js;
use LogicException;
use UnitEnum;

/**
 * C03 Queues (staff-console-map.md §2, §4; issue #454), over ListQueue
 * (#166, #170, #174, Q140). The person picks one of the queue tabs their
 * roles open, and sees its cases, longest-waiting first, with the state,
 * the lead office, the escalation level and since when, in Addis Ababa
 * time. Everything is read in the person's RLS context, so a case they
 * cannot see, or are excluded from, never appears. No bulk actions (§6);
 * a row opens the case (C05, #458).
 *
 * The Gate D layout (issue #1207; §28): the person's tabs in a row above
 * the table, each with its count, the prototype's six first (Triage, My
 * cases, At risk or breached, Escalated to me, Appeals, Independent
 * queue), then the rest of §4. The first tab is chosen when the page
 * opens, and its count is on the menu entry. The filter stays and follows
 * the tabs. Each row also gives when the case was received (both
 * calendars), its category, woreda, channel and language, its flags
 * (urgent, senior official, assisted) and its deadline from
 * sla.queue_deadlines: the soonest due time of its running clocks in both
 * calendars, coloured by health, or "Paused". No checkboxes, and no AI
 * category guess: the category is the one on the case.
 */
final class QueuesPage extends Page implements HasTable
{
    use InteractsWithTable;

    /** Every role that opens at least one queue tab (CaseQueue::roles()). */
    public const ROLES = ['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head', 'appellate_officer'];

    public const PER_PAGE = 25;

    protected string $view = 'filament.pages.queues';

    protected static ?string $slug = 'queues';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-inbox-stack';

    protected static ?int $navigationSort = 0;

    /** @var ?list<string> the tabs the person may open, read once per request */
    private ?array $open = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, self::ROLES);
    }

    public static function getNavigationLabel(): string
    {
        return __('Queues');
    }

    public function getTitle(): string
    {
        return __('Queues');
    }

    /**
     * The count on the menu entry, as in the Gate D prototype (issue #1172):
     * the cases in the person's first queue tab, read in their RLS context
     * like the tab itself. None when that tab is empty. Filament asks only
     * when the page opens for the person (Page::registerNavigationItems).
     */
    public static function getNavigationBadge(): ?string
    {
        $user = Filament::auth()->user();
        $queue = self::firstQueue();
        if (! $user instanceof StaffUser || $queue === null) {
            return null;
        }

        try {
            $count = count(app(ListQueue::class)->handle($user, $queue));
        } catch (QueueNotAllowed) {
            return null;
        }

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        $queue = self::firstQueue();
        if ($queue === null) {
            return null;
        }

        $tip = __('Cases in the :queue tab', ['queue' => MyWorkPage::queues()[$queue->value]]);

        return is_string($tip) ? $tip : null;
    }

    /**
     * The order of the queue tabs (issue #1207): the six of the Gate D
     * prototype first, then the rest in the order of §4.
     *
     * @return list<CaseQueue>
     */
    public static function order(): array
    {
        return [
            CaseQueue::Triage, CaseQueue::MyCases, CaseQueue::AtRiskOrBreached, CaseQueue::EscalatedToMe,
            CaseQueue::Appeals, CaseQueue::IndependentQueue,
            CaseQueue::NotAccepted, CaseQueue::AwaitingCitizen, CaseQueue::OnHoldReviewDue, CaseQueue::Approvals,
            CaseQueue::SuspectedSpam,
        ];
    }

    /** The first queue tab the person's roles open, in the order of the tabs. */
    private static function firstQueue(): ?CaseQueue
    {
        $user = Filament::auth()->user();
        if (! $user instanceof StaffUser) {
            return null;
        }

        $access = app(CaseRoleAccess::class);
        foreach (self::order() as $queue) {
            if ($access->actsAs($user, $queue->roles())) {
                return $queue;
            }
        }

        return null;
    }

    /**
     * The queue tabs the person's roles open, in the order of the tabs.
     *
     * @return list<string>
     */
    public function open(): array
    {
        if ($this->open !== null) {
            return $this->open;
        }

        $user = $this->user();
        $access = app(CaseRoleAccess::class);

        return $this->open = array_values(array_map(
            fn (CaseQueue $queue): string => $queue->value,
            array_filter(self::order(), fn (CaseQueue $queue): bool => $access->actsAs($user, $queue->roles())),
        ));
    }

    /**
     * The tabs row (issue #1207): each of the person's tabs with its count
     * of cases, read in their RLS context, and the one chosen.
     *
     * @return list<array{key: string, label: string, count: int, active: bool, color: string, click: string}>
     */
    public function tabs(): array
    {
        $open = $this->open();
        if ($open === []) {
            return [];
        }

        $active = self::queue($this->tableFilters, $open);
        $labels = MyWorkPage::queues();
        $tabs = [];
        foreach ($open as $key) {
            $count = count(app(ListQueue::class)->handle($this->user(), CaseQueue::from($key)));
            $tabs[] = [
                'key' => $key,
                'label' => $labels[$key],
                'count' => $count,
                'active' => $key === $active,
                'color' => self::tabColor($key, $count),
                'click' => 'showQueue('.Js::from($key)->toHtml().')',
            ];
        }

        return $tabs;
    }

    /** Shows one of the person's tabs; another name is not read. */
    public function showQueue(string $queue): void
    {
        if (! in_array($queue, $this->open(), true)) {
            return;
        }

        $filters = $this->tableFilters ?? [];
        $filters['queue'] = ['value' => $queue];
        $this->tableFilters = $filters;
        $this->updatedTableFilters();
    }

    /** The colour of a tab's count, as in the prototype: an empty tab is grey. */
    public static function tabColor(string $queue, int $count): string
    {
        if ($count === 0) {
            return 'gray';
        }

        return match ($queue) {
            CaseQueue::AtRiskOrBreached->value => 'danger',
            CaseQueue::Triage->value, CaseQueue::SuspectedSpam->value => 'warning',
            CaseQueue::Appeals->value, CaseQueue::IndependentQueue->value => 'info',
            default => 'gray',
        };
    }

    /**
     * One page of the cases in $queue, keyed by case, each with its
     * category and its deadline (issue #1207), read for that page only.
     *
     * @return LengthAwarePaginator<string, array<string, mixed>>
     */
    public function cases(string $queue, int $page, int $perPage): LengthAwarePaginator
    {
        $user = $this->user();
        $rows = [];
        foreach (app(ListQueue::class)->handle($user, CaseQueue::from($queue)) as $case) {
            $rows[$case['id']] = $case;
        }

        $slice = array_slice($rows, ($page - 1) * $perPage, min($perPage, ListQueueDeadlines::MAX), true);
        $ids = array_map('strval', array_keys($slice));
        $categories = app(ListCaseCategories::class)->handle($user, $ids);
        $deadlines = app(ListQueueDeadlines::class)->handle($user, $ids);
        foreach ($slice as $id => $case) {
            $deadline = $deadlines[$id] ?? null;
            $slice[$id] = $case + [
                'category' => $categories[$id] ?? null,
                'due_at' => $deadline['due_at'] ?? null,
                'paused' => $deadline['paused'] ?? false,
                'health' => $deadline['health'] ?? null,
            ];
        }

        /** @var LengthAwarePaginator<string, array<string, mixed>> $paginator */
        $paginator = new LengthAwarePaginator($slice, count($rows), $perPage, $page);

        return $paginator;
    }

    public function table(Table $table): Table
    {
        $open = $this->open();

        return $table
            ->records(fn (?array $filters, int|string $page, int|string $recordsPerPage): LengthAwarePaginator => $this->cases(
                self::queue($filters, $open),
                max(1, (int) $page),
                max(1, (int) $recordsPerPage),
            ))
            ->paginated([self::PER_PAGE, 50, 100])
            ->defaultPaginationPageOption(self::PER_PAGE)
            ->filters([
                SelectFilter::make('queue')->label(__('Queue'))
                    ->options(array_combine($open, array_map(fn (string $key): string => MyWorkPage::queues()[$key], $open)))
                    ->default($open[0] ?? null)
                    ->selectablePlaceholder(false),
            ])
            ->columns([
                TextColumn::make('reference')->label(__('Case'))->fontFamily('mono'),
                TextColumn::make('received_at')->label(__('Received'))
                    ->formatStateUsing(fn (string $state): string => MyWorkPage::bothCalendars($state)),
                TextColumn::make('category')->label(__('Category'))->placeholder(__('Not chosen yet')),
                TextColumn::make('woreda_name')->label(__('Woreda'))->placeholder(__('Not given')),
                TextColumn::make('channel')->label(__('Channel'))
                    ->formatStateUsing(fn (string $state): string => ExecutiveDashboardPage::channels()[$state] ?? $state)
                    ->placeholder(__('Not known')),
                TextColumn::make('locale')->label(__('Language'))
                    ->formatStateUsing(fn (string $state): string => CasePage::languages()[$state] ?? $state)
                    ->placeholder(__('Not known')),
                TextColumn::make('flags')->label(__('Flags'))->badge()
                    ->state(fn (array $record): array => self::flags($record))
                    ->color(fn (string $state): string => self::flagColor($state)),
                TextColumn::make('deadline')->label(__('Deadline'))->badge()
                    ->state(fn (array $record): ?string => self::deadline($record))
                    ->color(fn (array $record): string => self::deadlineColor($record))
                    ->placeholder(__('No running clock')),
                TextColumn::make('state')->label(__('State'))
                    ->formatStateUsing(fn (string $state): string => MyWorkPage::state($state)),
                TextColumn::make('lead_office_name')->label(__('Lead office'))->placeholder(__('No lead office yet')),
                TextColumn::make('escalation_level')->label(__('Level'))->badge()
                    ->formatStateUsing(fn (int $state): string => 'L'.$state)
                    ->color(fn (int $state): string => self::levelColor($state)),
                TextColumn::make('since')->label(__('In this state since'))
                    ->dateTime('Y-m-d H:i', EthiopianCalendar::timezone()),
            ])
            ->recordUrl(fn (array $record): string => CasePage::urlFor($record['id']))
            ->emptyStateHeading(__('No case is in this queue.'));
    }

    /**
     * The tab chosen in the filter when the person may open it, else their
     * first: a value sent by hand for another tab is not read.
     *
     * @param  array<string, mixed>|null  $filters
     * @param  list<string>  $open
     */
    public static function queue(?array $filters, array $open): string
    {
        $chosen = $filters['queue'] ?? null;
        $chosen = is_array($chosen) ? ($chosen['value'] ?? null) : null;

        if (is_string($chosen) && in_array($chosen, $open, true)) {
            return $chosen;
        }

        return $open[0] ?? throw new LogicException('No queue tab is open to this person.');
    }

    /**
     * The flags of a queue row, as in the prototype (issue #1207): urgent,
     * about a senior official, filed for the citizen at a desk or on paper.
     *
     * @param  array<string, mixed>  $record
     * @return list<string>
     */
    public static function flags(array $record): array
    {
        $flags = [];
        foreach (self::flagLabels() as $key => $label) {
            if (($record[$key] ?? false) === true) {
                $flags[] = $label;
            }
        }

        return $flags;
    }

    /** @return array<string, string> row key => flag */
    public static function flagLabels(): array
    {
        return [
            'is_urgent' => __('Urgent'),
            'senior_official' => __('Senior official'),
            'assisted' => __('Assisted'),
        ];
    }

    public static function flagColor(string $flag): string
    {
        return match (array_search($flag, self::flagLabels(), true)) {
            'is_urgent' => 'danger',
            'senior_official' => 'info',
            default => 'success',
        };
    }

    /**
     * The deadline of a queue row: "Paused" while one of its clocks is
     * paused, else the soonest due time in both calendars; none when no
     * staff clock runs.
     *
     * @param  array<string, mixed>  $record
     */
    public static function deadline(array $record): ?string
    {
        if (($record['paused'] ?? false) === true) {
            return __('Paused');
        }

        $due = $record['due_at'] ?? null;

        return is_string($due) ? MyWorkPage::bothCalendars($due) : null;
    }

    /**
     * Red past the due time, amber at risk, green on track, grey paused.
     *
     * @param  array<string, mixed>  $record
     */
    public static function deadlineColor(array $record): string
    {
        if (($record['paused'] ?? false) === true) {
            return 'gray';
        }

        return match ($record['health'] ?? null) {
            'breached' => 'danger',
            'at_risk' => 'warning',
            'on_track' => 'success',
            default => 'gray',
        };
    }

    /** An escalated case stands out; a case at L0 does not. */
    public static function levelColor(int $level): string
    {
        return $level > 0 ? 'warning' : 'gray';
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser) {
            throw new LogicException('The queues are for a signed-in staff member.');
        }

        return $user;
    }
}
