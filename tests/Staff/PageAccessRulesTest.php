<?php

use App\Filament\Admin\Pages\AdminHome;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\Pages\MySessions;
use App\Filament\Pages\NotificationsPage;
use App\Filament\Pages\StaffHome;
use App\Filament\Pages\UserGuidePage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/*
| Every page has its own access rule (staff-console-map.md §8 item 1;
| issue #600). The GMS has no Filament resources: both panels are pages,
| and each page decides who opens it in its own canAccess, or in a trait
| such as DpoOnly. Six pages are open to every member of staff who has
| signed in, and each shows them only their own things: the staff home
| (#1155), whose parts each follow the rule of the page they come from,
| the user guide (#1248), which holds no case data,
| My sessions, the profile and the notification centre (#578), which
| links to a case only for someone who may open it. The admin home is
| open to everyone the admin panel admits; the panel refuses the rest.
| A page's actions are checked again by the database function the action
| calls (item 3).
|
| The test reads the rule from each page, then signs in a member of staff
| who holds no role: every other page refuses them, by canAccess and by
| HTTP. A member of staff in each role is the control: each page opens to
| exactly the roles in PGA_TABLE. Synthetic staff only.
*/

/** Pages open to every member of staff who has signed in. */
const PGA_OPEN = [StaffHome::class, AdminHome::class, MySessions::class, EditProfile::class, NotificationsPage::class, UserGuidePage::class];

/** Every role a member of staff can hold (domain-model.md §7). */
const PGA_ROLES = [
    'triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head',
    'appellate_officer', 'president_office_viewer', 'intake_clerk', 'translator', 'dpo', 'auditor', 'administrator',
    'content_owner', 'shutdown_deputy',
];

/**
 * Who opens each page that is not open to all, by the page's short class
 * name (staff-console-map.md §4-§5; domain-model.md §7). A change to who
 * may open a page changes this table in the same pull request.
 */
const PGA_TABLE = [
    'MyWorkPage' => ['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head'],
    'QueuesPage' => ['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head', 'appellate_officer'],
    'SearchPage' => ['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head', 'appellate_officer'],
    'CasePage' => ['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head', 'appellate_officer'],
    'CaseWorkspacePage' => ['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head', 'appellate_officer'],
    'CorrectiveActionsPage' => ['case_officer', 'supervisor', 'office_head'],
    'HelpRequestsPage' => ['case_officer', 'supervisor', 'office_head'],
    'ConflictsPage' => ['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head', 'appellate_officer'],
    'TranslationRequestsPage' => ['translator'],
    'UnsealPage' => ['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head', 'appellate_officer', 'dpo'],
    'ExecutiveDashboardPage' => ['office_head', 'president_office_viewer'],
    'OfficeScorecardsPage' => ['office_head', 'president_office_viewer'],
    'ScheduledReportsPage' => ['office_head', 'president_office_viewer'],
    'DeskFilingPage' => ['intake_clerk'],
    'CallBacksPage' => ['intake_clerk'],
    'HotlineNumbers' => ['administrator'],
    'ChannelSettingsPage' => ['administrator'],
    'FeatureFlagsPage' => ['administrator'],
    'AiSwitchesPage' => ['administrator'],
    'AuditIntegrity' => ['dpo', 'auditor'],
    'SystemHealth' => ['administrator'],
    'HolidayCalendarPage' => ['content_owner'],
    'ShutdownsPage' => ['grievance_office_head', 'shutdown_deputy'],
    'SlaPoliciesPage' => ['administrator'],
    'JoinersLeaversPage' => ['administrator'],
    'EscalationLaddersPage' => ['administrator'],
    'RoleRequestsPage' => ['administrator'],
    'StaffAccountsPage' => ['administrator'],
    'AccountRequestsPage' => ['administrator'],
    'FactorResetsPage' => ['administrator'],
    'ReferralDirectoryPage' => ['content_owner'],
    'GeographyPage' => ['content_owner'],
    'OrgDirectoryPage' => ['content_owner'],
    'WalkInLocationsPage' => ['content_owner'],
    'DeskDisplaysPage' => ['administrator'],
    'CategoriesPage' => ['content_owner'],
    'QuestionnairesPage' => ['content_owner'],
    'TemplatesPage' => ['translator', 'content_owner'],
    'RetentionPoliciesPage' => ['dpo'],
    'AiGovernancePage' => ['dpo', 'administrator'],
    'TranslationsPage' => ['translator'],
    'RootCausesPage' => ['content_owner'],
    'AuditLogPage' => ['dpo', 'auditor'],
    'BreachRegisterPage' => ['dpo', 'auditor'],
    'SubjectRequestsPage' => ['dpo', 'auditor'],
    'LegalHoldsPage' => ['dpo', 'auditor'],
    'DeletionCertificatesPage' => ['dpo', 'auditor'],
    'DataProtectionPage' => ['dpo', 'auditor'],
    'OfficialsForFilersPage' => ['administrator'],
];

/** A member of staff who can sign in, with $role across the region if one is given. */
function pgaStaff(string $email, ?string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-pga';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    if ($role !== null) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
        DB::select('SELECT access.refresh_staff_scopes(?)', [$user->id]);
    }

    return $user->refresh();
}

/**
 * Every page of both panels, with the panel it is on.
 *
 * @return array<class-string<Page>, string>
 */
function pgaPages(): array
{
    $pages = [];
    foreach (['staff', 'admin'] as $panel) {
        foreach (Filament::getPanel($panel)->getPages() as $page) {
            $pages[$page] = $panel;
        }
    }
    $pages[EditProfile::class] = 'staff';

    return $pages;
}

/** Whether $user may open $page on its panel. */
function pgaCanAccess(StaffUser $user, string $page, string $panel): bool
{
    Filament::setCurrentPanel(Filament::getPanel($panel));
    test()->actingAs($user);

    return $page::canAccess();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Pga');
    $this->approver = $this->staff('Approver Pga');
});

it('gives every page but the open ones an access rule of its own', function () {
    $pages = pgaPages();

    $classes = [];
    foreach (['app/Filament/Pages', 'app/Filament/Admin/Pages', 'app/Filament/Auth'] as $dir) {
        foreach (glob(base_path($dir.'/*.php')) ?: [] as $file) {
            $classes[] = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file, strlen(base_path('app/'))));
        }
    }
    $unlisted = array_values(array_filter($classes, fn (string $class): bool => is_subclass_of($class, Page::class) && ! isset($pages[$class])
        && ! in_array($class, [Login::class], true)));

    $without = [];
    foreach (array_keys($pages) as $page) {
        $declared = (new ReflectionMethod($page, 'canAccess'))->getDeclaringClass()->getName();
        if ($declared !== $page && ! in_array($page, PGA_OPEN, true)) {
            $without[] = "{$page} (from {$declared})";
        }
    }

    expect(count($pages))->toBeGreaterThan(40)
        ->and($unlisted)->toBe([])
        ->and($without)->toBe([]);
});

it('refuses every other page to a member of staff who holds no role', function () {
    $nobody = pgaStaff('nobody.pga@gms.invalid', null);

    $opened = [];
    foreach (pgaPages() as $page => $panel) {
        if (pgaCanAccess($nobody, $page, $panel) !== in_array($page, PGA_OPEN, true)) {
            $opened[] = $page;
        }
    }

    expect($opened)->toBe([]);
});

it('answers 403 to that member of staff on every other GET route of both panels', function () {
    $nobody = pgaStaff('nobody.pga@gms.invalid', null);
    StaffSession::start(session()->driver());
    $this->actingAs($nobody);

    $open = ['/', '/my-sessions', '/profile', '/notifications', '/guide'];
    $wrong = [];
    $checked = 0;
    /** @var Route $route */
    foreach (app('router')->getRoutes() as $route) {
        $name = (string) $route->getName();
        if (! in_array('GET', $route->methods(), true) || ! (str_starts_with($name, 'filament.staff.pages.') || str_starts_with($name, 'filament.admin.')
            || in_array($name, ['filament.staff.auth.profile'], true))) {
            continue;
        }
        if (str_starts_with($name, 'filament.admin.auth.')) {
            continue;
        }
        $path = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', '00000000-0000-4000-8000-000000000000', $route->uri()), '/');
        $status = $this->get($path)->getStatusCode();
        $checked++;
        if (in_array($path, $open, true) ? $status !== 200 : $status !== 403) {
            $wrong[] = "{$path} {$status}";
        }
    }

    expect($checked)->toBeGreaterThan(40)
        ->and($wrong)->toBe([]);
});

it('opens each page to the roles in the table and to no other, so each refusal is about the role', function () {
    $pages = pgaPages();
    $openedBy = [];

    foreach (PGA_ROLES as $role) {
        $user = pgaStaff($role.'.pga@gms.invalid', $role);
        foreach ($pages as $page => $panel) {
            if (pgaCanAccess($user, $page, $panel)) {
                $openedBy[class_basename($page)][] = $role;
            }
        }
    }

    $open = array_map(class_basename(...), PGA_OPEN);
    foreach ($open as $page) {
        expect($openedBy[$page] ?? [])->toBe(PGA_ROLES, $page);
    }

    $closed = array_diff_key($openedBy, array_flip($open));
    $table = PGA_TABLE;
    ksort($closed);
    ksort($table);

    expect($closed)->toBe($table);
});

it('names on each console home the roles that open each page, as the table has them', function (string $home) {
    $wrong = [];
    foreach ($home::groups() as $group => $pages) {
        foreach ($pages as $page => $roles) {
            $named = array_values(array_intersect($roles, PGA_ROLES));
            $want = PGA_TABLE[class_basename($page)] ?? null;
            sort($named);
            if ($want !== null) {
                sort($want);
            }
            if ($named !== $want) {
                $wrong[] = "{$group}: ".class_basename($page);
            }
        }
    }

    expect($wrong)->toBe([]);
})->with(['staff home' => [StaffHome::class], 'admin home' => [AdminHome::class]]);

it('shows every page of both menus on a console home, so none is out of sight (issue #1159)', function () {
    $mapped = [];
    foreach ([StaffHome::class, AdminHome::class] as $home) {
        foreach ($home::groups() as $pages) {
            $mapped = [...$mapped, ...array_keys($pages)];
        }
    }

    $missing = [];
    foreach (pgaPages() as $page => $panel) {
        if ($page::shouldRegisterNavigation() && ! in_array($page, PGA_OPEN, true) && ! in_array($page, $mapped, true)) {
            $missing[] = $page;
        }
    }

    expect($missing)->toBe([]);
});
