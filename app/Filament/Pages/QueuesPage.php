<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Cases\ListQueue;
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

    /** The first queue tab the person's roles open, in the order of §4. */
    private static function firstQueue(): ?CaseQueue
    {
        $user = Filament::auth()->user();
        if (! $user instanceof StaffUser) {
            return null;
        }

        $access = app(CaseRoleAccess::class);
        foreach (CaseQueue::cases() as $queue) {
            if ($access->actsAs($user, $queue->roles())) {
                return $queue;
            }
        }

        return null;
    }

    /**
     * The queue tabs the person's roles open, in the order of §4.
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
            array_filter(CaseQueue::cases(), fn (CaseQueue $queue): bool => $access->actsAs($user, $queue->roles())),
        ));
    }

    /**
     * One page of the cases in $queue, keyed by case.
     *
     * @return LengthAwarePaginator<string, array<string, mixed>>
     */
    public function cases(string $queue, int $page, int $perPage): LengthAwarePaginator
    {
        $rows = [];
        foreach (app(ListQueue::class)->handle($this->user(), CaseQueue::from($queue)) as $case) {
            $rows[$case['id']] = $case;
        }

        /** @var LengthAwarePaginator<string, array<string, mixed>> $paginator */
        $paginator = new LengthAwarePaginator(array_slice($rows, ($page - 1) * $perPage, $perPage, true), count($rows), $perPage, $page);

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
                    ->options(array_intersect_key(MyWorkPage::queues(), array_flip($open)))
                    ->default($open[0] ?? null)
                    ->selectablePlaceholder(false),
            ])
            ->columns([
                TextColumn::make('reference')->label(__('Case'))->fontFamily('mono'),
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
