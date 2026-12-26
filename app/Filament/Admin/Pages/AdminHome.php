<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Access\ListRoleRequests;
use App\Actions\Access\StaffAccountRequests;
use App\Actions\Access\StaffAccounts;
use App\Actions\Access\StaffFactorResets;
use App\Actions\Audit\ShowAuditIntegrity;
use App\Actions\Config\ChannelSettings;
use App\Actions\Config\ListFeatureSwitches;
use App\Actions\Health\ShowSystemHealth;
use App\Actions\Sla\HolidayCalendar;
use App\Actions\Translation\TranslationEditor;
use App\Filament\Pages\MyWorkPage;
use App\Filament\Pages\StaffHome;
use App\Filament\Support\ConsoleHome;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Filament\Pages\Page;
use LogicException;

/**
 * The admin console's home (issue #1155). The Gate D prototype has no
 * admin home, so this one follows its admin menu (ADMIN_NAV): what waits
 * for a decision under the two-person rule first, then the people, the
 * channels, the system's health and the switches, then a card for the
 * translators and one for the auditors; and for the content owners, the
 * auditors and the DPO, and the shutdown officers (issue #1239). A card shows only to someone its
 * page opens for, and reads through the action that page uses, in the
 * person's database context. Open to everyone the admin panel admits
 * (PageAccessRulesTest); the panel itself admits only the admin roles.
 */
class AdminHome extends Dashboard
{
    protected string $view = 'filament.admin.pages.admin-home';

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

    /** No Filament widgets: the page draws its own cards. */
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
        $admin = StaffAccountsPage::canAccess();

        $decisions = null;
        $administrators = null;
        $people = null;
        if ($admin) {
            $decisions = self::decisions(
                $user->id,
                app(ListRoleRequests::class)->handle($user),
                app(StaffAccountRequests::class)->list($user),
                app(StaffFactorResets::class)->list($user),
            );

            $accounts = app(StaffAccounts::class)->list($user);
            $active = array_values(array_filter($accounts, fn (array $a): bool => $a['status'] === 'active'));
            $administrators = count(array_filter($active, fn (array $a): bool => in_array('administrator', array_column($a['roles'], 'role'), true)));
            $people = [
                'active' => count($active),
                'no_mfa' => count(array_filter($active, fn (array $a): bool => ! $a['mfa'])),
                'locked' => count(array_filter($active, fn (array $a): bool => $a['locked'])),
                'no_role' => count(array_filter($active, fn (array $a): bool => $a['roles'] === [])),
                'url' => StaffAccountsPage::getUrl(),
            ];
        }

        $channels = null;
        if (ChannelSettingsPage::canAccess()) {
            $channels = [
                'rows' => array_map(fn (array $c): array => ['channel' => ChannelSettingsPage::channelName($c['channel']), 'paused' => $c['paused']], app(ChannelSettings::class)->list($user)),
                'url' => ChannelSettingsPage::getUrl(),
            ];
        }

        $health = null;
        if (SystemHealth::canAccess()) {
            $report = app(ShowSystemHealth::class)->handle($user);
            $failing = array_values(array_filter($report['checks'], fn (array $c): bool => ! in_array($c['status'], ['ok', 'not_run', 'skipped'], true)));
            $health = [
                'checked_at' => $report['checked_at'] === null ? null : MyWorkPage::time($report['checked_at']),
                'ok' => count(array_filter($report['checks'], fn (array $c): bool => $c['status'] === 'ok')),
                'failing' => array_map(fn (array $c): string => $c['name'], $failing),
                'not_run' => count(array_filter($report['checks'], fn (array $c): bool => $c['status'] === 'not_run')),
                'url' => SystemHealth::getUrl(),
            ];
        }

        $switches = null;
        if (FeatureFlagsPage::canAccess()) {
            $list = app(ListFeatureSwitches::class)->handle($user);
            $switches = [
                'flags_on' => count(array_filter($list['flags'], fn (array $f): bool => $f['enabled'])),
                'flags' => count($list['flags']),
                'ai_on' => count(array_filter($list['switches'], fn (array $s): bool => $s['enabled'])),
                'ai' => count($list['switches']),
                'url' => FeatureFlagsPage::getUrl(),
            ];
        }

        $coverage = null;
        if (TranslationsPage::canAccess()) {
            $coverage = [
                'rows' => array_map(fn (array $c): array => [
                    'locale' => self::language($c['locale']),
                    'approved' => $c['approved'],
                    'keys' => $c['keys'],
                    'missing' => $c['missing'],
                    'ready' => $c['citizen_ready'],
                ], app(TranslationEditor::class)->coverage($user)),
                'url' => TranslationsPage::getUrl(),
            ];
        }

        $content = null;
        if (QuestionnairesPage::canAccess()) {
            $year = app(EthiopianCalendar::class)->toEthiopian(CarbonImmutable::now(EthiopianCalendar::timezone()))->year;
            $content = [
                'drafts' => count(array_filter(app(QuestionnairesPage::class)->rows(), fn (array $q): bool => ($q['has_draft'] ?? false) === true)),
                'unconfirmed' => count(array_filter(app(HolidayCalendar::class)->year($user, $year), fn (array $h): bool => ! $h['confirmed'])),
                'year' => $year,
                'questionnaires_url' => QuestionnairesPage::getUrl(),
                'holidays_url' => HolidayCalendarPage::getUrl(),
            ];
        }

        $privacy = null;
        if (DataProtectionPage::canAccess()) {
            $tabs = app(DataProtectionPage::class)->overview()['tabs'];
            $privacy = [
                'requests' => array_column($tabs, 'count', 'key')['requests'] ?? 0,
                'notes' => array_map(fn (array $tab): string => $tab['label'].': '.$tab['note'], $tabs),
                'url' => DataProtectionPage::getUrl(),
            ];
        }

        $shutdown = null;
        if (ShutdownsPage::canAccess()) {
            $rows = array_values(app(ShutdownsPage::class)->rows());
            $open = array_values(array_filter($rows, fn (array $r): bool => $r['open']));
            $ended = array_values(array_filter($rows, fn (array $r): bool => ! $r['open'] && $r['ended_at'] !== null));
            usort($ended, fn (array $a, array $b): int => strcmp((string) $b['ended_at'], (string) $a['ended_at']));
            $shutdown = [
                'since' => $open === [] ? null : MyWorkPage::time($open[0]['started_at']),
                'last_ended' => $ended === [] ? null : MyWorkPage::time((string) $ended[0]['ended_at']),
                'url' => ShutdownsPage::getUrl(),
            ];
        }

        $audit = null;
        if (AuditIntegrity::canAccess()) {
            $status = app(ShowAuditIntegrity::class)->handle($user);
            $audit = [
                'sound' => $status['last_check']['sound'] ?? null,
                'checked_at' => isset($status['last_check']) ? MyWorkPage::time($status['last_check']['checked_at']) : null,
                'since_anchor' => $status['events_since_anchor'],
                'url' => AuditIntegrity::getUrl(),
            ];
        }

        return $this->home = [
            'roles' => ConsoleHome::roles(app(AdminPanelAccess::class)->roles($user)),
            'decisions' => $decisions,
            'administrators' => $administrators,
            'people' => $people,
            'channels' => $channels,
            'health' => $health,
            'switches' => $switches,
            'coverage' => $coverage,
            'content' => $content,
            'privacy' => $privacy,
            'shutdown' => $shutdown,
            'audit' => $audit,
            'staff_url' => StaffHome::getUrl(panel: 'staff'),
            'map' => ConsoleHome::map(self::groups()),
        ];
    }

    /**
     * The requests still open under the two-person rule, by kind: those
     * the person may decide ("mine": somebody else asked, and it is not
     * about them) and those that wait for another administrator.
     *
     * @param  list<array{requested_by: string, decision: ?string, staff_user_id?: string}>  $roles
     * @param  list<array{requested_by: string, decision: ?string}>  $accounts
     * @param  list<array{requested_by: string, decision: ?string, staff_user_id?: string}>  $resets
     * @return array{rows: list<array{label: string, url: string, mine: int, others: int}>, total: int}
     */
    public static function decisions(string $me, array $roles, array $accounts, array $resets): array
    {
        $split = function (array $items) use ($me): array {
            $open = array_filter($items, fn (array $i): bool => $i['decision'] === null);
            $waiting = array_filter($open, fn (array $i): bool => $i['requested_by'] === $me || ($i['staff_user_id'] ?? null) === $me);

            return [count($open) - count($waiting), count($waiting)];
        };

        $rows = [];
        foreach ([
            [__('Role requests'), RoleRequestsPage::getUrl(), $roles],
            [__('New staff accounts'), AccountRequestsPage::getUrl(), $accounts],
            [__('Sign-in resets'), FactorResetsPage::getUrl(), $resets],
        ] as [$label, $url, $items]) {
            [$mine, $others] = $split($items);
            $rows[] = ['label' => $label, 'url' => $url, 'mine' => $mine, 'others' => $others];
        }

        return ['rows' => $rows, 'total' => array_sum(array_column($rows, 'mine'))];
    }

    /**
     * The admin menu's groups and their pages, in order, as in the Gate D
     * prototype (ADMIN_NAV), with Assurance for the auditors and the DPO,
     * each page with the roles that open it (PageAccessRulesTest checks
     * them).
     *
     * @return array<string, array<class-string<Page>, list<string>>>
     */
    public static function groups(): array
    {
        $admin = ['administrator'];
        $content = ['content_owner'];
        $reviewers = ['auditor', 'dpo'];

        return [
            __('Organisation') => [
                OrgDirectoryPage::class => $content, GeographyPage::class => $content, StaffAccountsPage::class => $admin, JoinersLeaversPage::class => $admin,
                RoleRequestsPage::class => $admin, AccountRequestsPage::class => $admin, FactorResetsPage::class => $admin,
                OfficialsForFilersPage::class => $admin, WalkInLocationsPage::class => $content, DeskDisplaysPage::class => $admin,
            ],
            __('Case configuration') => [
                CategoriesPage::class => $content, QuestionnairesPage::class => $content, SlaPoliciesPage::class => $admin, EscalationLaddersPage::class => $admin,
                HolidayCalendarPage::class => $content, ReferralDirectoryPage::class => $content, RootCausesPage::class => $content,
                ShutdownsPage::class => ['grievance_office_head', 'shutdown_deputy'], RetentionPoliciesPage::class => ['dpo'],
            ],
            __('Content & channels') => [
                TemplatesPage::class => ['content_owner', 'translator', 'language_reviewer'], TranslationsPage::class => ['translator', 'language_reviewer'],
                ChannelSettingsPage::class => $admin, HotlineNumbers::class => $admin,
            ],
            __('Platform') => [
                FeatureFlagsPage::class => $admin, AiSwitchesPage::class => $admin, AiGovernancePage::class => ['administrator', 'dpo'],
                AuditIntegrity::class => $reviewers, SystemHealth::class => $admin,
            ],
            __('Assurance') => [
                AuditLogPage::class => $reviewers, DataProtectionPage::class => $reviewers, BreachRegisterPage::class => $reviewers, SubjectRequestsPage::class => $reviewers,
                LegalHoldsPage::class => $reviewers, DeletionCertificatesPage::class => $reviewers,
            ],
        ];
    }

    /** A language by its own name, as the admin home and D14's tiles show it. */
    public static function language(string $locale): string
    {
        return match ($locale) {
            'en' => 'English',
            'am' => 'አማርኛ',
            'om' => 'Afaan Oromoo',
            'har' => 'ሐረሪ',
            default => $locale,
        };
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser) {
            throw new LogicException('The admin home is for a signed-in staff member.');
        }

        return $user;
    }
}
