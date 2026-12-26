<?php

namespace App\Filament\Pages;

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Access\CaseRoleAccess;
use App\Actions\Cases\ListTranslationQueue;
use App\Actions\Cases\OfficeHelp;
use App\Actions\Identity\ListUnsealRequests;
use App\Actions\Intake\CallBacks;
use App\Actions\Sla\WorkingDaysLeft;
use App\Filament\Admin\Pages\AdminHome;
use App\Filament\Admin\Pages\AuditLogPage;
use App\Filament\Admin\Pages\BreachRegisterPage;
use App\Filament\Admin\Pages\SubjectRequestsPage;
use App\Filament\Support\ConsoleHome;
use App\Models\StaffUser;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Filament\Pages\Page;
use LogicException;

/**
 * The staff console's home (issue #1155): Gate D screen C02 "My work" as
 * the start page (staff-console-map.md §2), with a part for each other
 * kind of work the person's roles give. A part shows only to the roles
 * that open its page, and every figure comes from the action that page
 * uses, in the person's database context, so the home shows nothing the
 * pages would not. Someone with no case role is told so in plain words,
 * and pointed to the admin console when they have one. Open to every
 * member of staff who has signed in (PageAccessRulesTest), like
 * Filament's own dashboard it replaces.
 */
class StaffHome extends Dashboard
{
    /** How many rows "Needs action today" and "Recent activity" show. */
    public const ROWS = 6;

    protected string $view = 'filament.pages.staff-home';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-home';

    /** @var ?array<string, mixed> */
    private ?array $home = null;

    public static function getNavigationLabel(): string
    {
        return __('Home');
    }

    public function getTitle(): string
    {
        return ConsoleHome::greeting($this->user()->name);
    }

    public function getSubheading(): string
    {
        return ConsoleHome::today();
    }

    /** No Filament widgets: the page draws its own parts. */
    public function getWidgets(): array
    {
        return [];
    }

    /**
     * Everything the page shows, read once per request; the view names
     * each part.
     *
     * @return array<string, mixed>
     */
    public function home(): array
    {
        if ($this->home !== null) {
            return $this->home;
        }

        $user = $this->user();
        $held = app(CaseRoleAccess::class)->held($user, ConsoleHome::CASE_ROLES);
        $has = fn (array $roles): bool => array_intersect($held, $roles) !== [];
        $adminRoles = app(AdminPanelAccess::class)->roles($user);

        $work = null;
        if ($has(MyWorkPage::ROLES)) {
            $mine = (new MyWorkPage)->work();
            $queue = fn (string $key): int => array_sum(array_map(fn (array $q): int => $q['key'] === $key ? $q['count'] : 0, $mine['queues']));
            $health = fn (string $key): int => count(array_filter($mine['clocks'], fn (array $row): bool => $row['health_key'] === $key));
            $work = [
                // The four counters of C02 in the Gate D prototype.
                'tiles' => [
                    ['label' => __('My cases'), 'count' => $queue('my_cases'), 'tone' => 'busy'],
                    // The prototype's "Due ≤ 2 business days" (issue #1205): the cases with a running deadline not yet passed, due within two working days.
                    ['label' => __('Due within 2 working days'), 'count' => self::dueSoon($mine['clocks'], fn (string $due): int => app(WorkingDaysLeft::class)->handle($user, $due)), 'tone' => 'alert'],
                    ['label' => __('At risk'), 'count' => $health('at_risk'), 'tone' => 'alert'],
                    ['label' => __('Breached'), 'count' => $health('breached'), 'tone' => 'danger'],
                    ['label' => __('Awaiting citizen'), 'count' => $queue('awaiting_citizen'), 'tone' => 'busy'],
                ],
                'today' => self::today($mine),
                'queues' => $mine['queues'],
                'my_work_url' => MyWorkPage::getUrl(),
                'queues_url' => QueuesPage::getUrl(),
            ];
        }

        $intake = null;
        if ($has(DeskFilingPage::ROLES)) {
            $intake = [
                'call_backs' => count(app(CallBacks::class)->list($user)),
                'file_url' => DeskFilingPage::getUrl(),
                'call_backs_url' => CallBacksPage::getUrl(),
            ];
        }

        $help = null;
        if ($has(HelpRequestsPage::ROLES)) {
            $open = array_filter(app(OfficeHelp::class)->inbox($user), fn (array $row): bool => $row['status'] === 'open');
            $help = [
                'open' => count($open),
                'overdue' => count(array_filter($open, fn (array $row): bool => $row['overdue'])),
                'url' => HelpRequestsPage::getUrl(),
            ];
        }

        $translation = null;
        if ($has(TranslationRequestsPage::ROLES)) {
            $translation = ['waiting' => count(app(ListTranslationQueue::class)->handle($user)), 'url' => TranslationRequestsPage::getUrl()];
        }

        $unseal = null;
        if ($has(UnsealPage::ROLES)) {
            $pending = array_filter(app(ListUnsealRequests::class)->handle($user), fn (array $row): bool => $row['status'] === 'pending');
            $unseal = ['pending' => count($pending), 'url' => UnsealPage::getUrl()];
        }

        $oversight = [];
        if ($has(ExecutiveDashboardPage::ROLES)) {
            $oversight = [
                ['label' => __('Executive dashboard'), 'url' => ExecutiveDashboardPage::getUrl(), 'about' => __('Volumes, backlog, on-time rate and ratings by month, office, woreda or channel.')],
                ['label' => __('Office scorecards'), 'url' => OfficeScorecardsPage::getUrl(), 'about' => __('Each office side by side: deadlines kept, appeals overturned, actions closed.')],
                ['label' => __('Scheduled reports'), 'url' => ScheduledReportsPage::getUrl(), 'about' => __('The monthly report in PDF and Word, in each language.')],
            ];
        }

        $centre = (new NotificationsPage)->centre();
        $activity = [
            ...$centre['items'],
            ...array_map(fn (array $alert): array => [...$alert, 'reference' => null, 'url' => null], $centre['alerts']),
        ];
        usort($activity, fn (array $a, array $b): int => strcmp($b['at'], $a['at']));

        return $this->home = [
            'roles' => ConsoleHome::roles([...$held, ...$adminRoles]),
            'work' => $work,
            'intake' => $intake,
            'help' => $help,
            'translation' => $translation,
            'unseal' => $unseal,
            'oversight' => $oversight,
            'activity' => [
                'unread' => $centre['unread'],
                'items' => array_slice($activity, 0, self::ROWS),
                'url' => NotificationsPage::getUrl(),
            ],
            'admin_url' => $adminRoles !== [] ? AdminHome::getUrl(panel: 'admin') : null,
            'map' => ConsoleHome::map(self::groups()),
        ];
    }

    /**
     * How many cases have a running deadline that has not passed and is due
     * within two working days (0 on the due day), counted as the SLA
     * calendar counts (WorkingDaysLeft): each case once.
     *
     * @param  list<array<string, mixed>>  $clocks  as MyWorkPage::work() gives them
     * @param  Closure(string): int  $daysLeft  the working days left to a due time
     */
    public static function dueSoon(array $clocks, Closure $daysLeft): int
    {
        $cases = [];
        foreach ($clocks as $row) {
            $case = $row['case_id'] ?? null;
            $due = $row['due_at'] ?? null;
            if (! is_string($case) || ! is_string($due) || isset($cases[$case]) || ($row['health_key'] ?? null) === 'breached') {
                continue;
            }
            $left = $daysLeft($due);
            if ($left >= 0 && $left <= 2) {
                $cases[$case] = true;
            }
        }

        return count($cases);
    }

    /**
     * "Needs action today": the breached deadlines, then those at risk, then
     * the interim replies due and the cases escalated to the person, each
     * case once, at most ROWS of them.
     *
     * @param  array{clocks: list<array<string, mixed>>, interim: list<array<string, mixed>>, queues: list<array{key: string, label: string, count: int}>, escalations: list<array<string, mixed>>}  $work
     * @return array{rows: list<array{reference: string, url: string, category: string, what: string, when: string, badge: string, tone: string}>, more: int}
     */
    public static function today(array $work): array
    {
        $rows = [];
        $clocks = $work['clocks'];
        // Soonest first, by the time itself: the shown text is in words (both calendars).
        usort($clocks, fn (array $a, array $b): int => CarbonImmutable::parse((string) ($a['due_at'] ?? $a['due']))->getTimestamp() <=> CarbonImmutable::parse((string) ($b['due_at'] ?? $b['due']))->getTimestamp());
        $category = fn (array $row): string => is_string($row['category'] ?? null) ? $row['category'] : __('Not chosen yet');
        foreach (['breached' => 'danger', 'at_risk' => 'warning'] as $key => $tone) {
            foreach ($clocks as $row) {
                if ($row['health_key'] === $key) {
                    $rows[] = ['reference' => (string) $row['reference'], 'url' => (string) $row['url'], 'category' => $category($row), 'what' => (string) $row['clock'], 'when' => (string) $row['due'], 'badge' => (string) $row['health'], 'tone' => $tone];
                }
            }
        }
        foreach ($work['interim'] as $row) {
            $rows[] = ['reference' => (string) $row['reference'], 'url' => (string) $row['url'], 'category' => $category($row), 'what' => __('Interim reply to the citizen'), 'when' => (string) $row['due'], 'badge' => __('Interim reply due'), 'tone' => 'warning'];
        }
        foreach ($work['escalations'] as $row) {
            $rows[] = ['reference' => (string) $row['reference'], 'url' => (string) $row['url'], 'category' => $category($row), 'what' => (string) $row['state'], 'when' => (string) $row['since'], 'badge' => __('Escalated :level', ['level' => (string) $row['level']]), 'tone' => 'info'];
        }

        $once = [];
        foreach ($rows as $row) {
            $once[$row['reference']] ??= $row;
        }
        $rows = array_values($once);

        return ['rows' => array_slice($rows, 0, self::ROWS), 'more' => max(0, count($rows) - self::ROWS)];
    }

    /**
     * The menu's groups and their pages, in order, as in the Gate D
     * prototype (Work, Oversight, Assurance), each with the roles that open
     * it (PageAccessRulesTest checks them). Assurance names the audit log
     * and the data protection pages, which live in the admin console.
     *
     * @return array<string, array<class-string<Page>, list<string>>>
     */
    public static function groups(): array
    {
        $reviewers = ['auditor', 'dpo'];

        return [
            __('Work') => [
                MyWorkPage::class => MyWorkPage::ROLES,
                QueuesPage::class => QueuesPage::ROLES,
                SearchPage::class => QueuesPage::ROLES,
                CaseWorkspacePage::class => QueuesPage::ROLES,
                DeskFilingPage::class => DeskFilingPage::ROLES,
                CallBacksPage::class => CallBacksPage::ROLES,
                HelpRequestsPage::class => HelpRequestsPage::ROLES,
                ConflictsPage::class => QueuesPage::ROLES,
                TranslationRequestsPage::class => TranslationRequestsPage::ROLES,
            ],
            __('Oversight') => [
                ExecutiveDashboardPage::class => ExecutiveDashboardPage::ROLES,
                OfficeScorecardsPage::class => OfficeScorecardsPage::ROLES,
                CorrectiveActionsPage::class => CorrectiveActionsPage::ROLES,
                ScheduledReportsPage::class => ScheduledReportsPage::ROLES,
            ],
            __('Assurance') => [
                AuditLogPage::class => $reviewers,
                SubjectRequestsPage::class => $reviewers,
                BreachRegisterPage::class => $reviewers,
                UnsealPage::class => UnsealPage::ROLES,
            ],
        ];
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser) {
            throw new LogicException('The home page is for a signed-in staff member.');
        }

        return $user;
    }
}
