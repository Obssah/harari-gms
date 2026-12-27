<?php

use App\Filament\Admin\Pages\AdminHome;
use App\Filament\Admin\Pages\AuditLogPage;
use App\Filament\Pages\DeskFilingPage;
use App\Filament\Pages\ExecutiveDashboardPage;
use App\Filament\Pages\MyWorkPage;
use App\Filament\Pages\QueuesPage;
use App\Filament\Pages\StaffHome;
use App\Filament\Pages\UserGuidePage;
use App\Filament\Support\ConsoleMenu;
use App\Models\StaffUser;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\StaffPanelProvider;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/*
| The console menu as the Gate D prototype draws it (issue #1172): every
| page in its group and place, a lock on the ones the person cannot open
| leading to the home page's list of who opens what, never to the page;
| the count on Queues; the design's names; the admin menu in the order of
| the admin home. One person per test, as Filament builds the menu once
| per request. Fixtures by the test superuser; the site as gms_staff.
| Synthetic staff and cases only.
*/

const CMN_OFFICE = '00000000-0000-7000-8000-000000001172';

/** A staff member who can sign in, with $role (if any) in force: in CMN_OFFICE for case roles, region-wide for the rest. */
function cmnStaff(string $email, ?string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Hanna '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cmn';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    if ($role !== null) {
        $office = in_array($role, ['case_officer', 'intake_clerk', 'supervisor'], true);
        DB::insert(
            'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$user->id, $role, $office ? 'office' : 'region', $office ? CMN_OFFICE : null, test()->granter, test()->approver],
        );
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office ? CMN_OFFICE : null]);
    }

    return $user->refresh();
}

/** A case in investigation in CMN_OFFICE, accepted by $officer. */
function cmnCase(string $reference, StaffUser $officer): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar('INSERT INTO cases.cases (reference, lead_office_id) VALUES (?, ?) RETURNING id', [$reference, CMN_OFFICE]);
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$id, CMN_OFFICE, $officer->id]);
}

/**
 * The menu Filament builds for the signed-in person in $panel: one row per
 * entry shown, in order, with its group, name, address and whether it is locked.
 *
 * @return list<array{group: ?string, label: string, url: ?string, locked: bool}>
 */
function cmnMenu(string $panel): array
{
    Filament::setCurrentPanel(Filament::getPanel($panel));
    $rows = [];
    foreach (Filament::getNavigation() as $group) {
        foreach ($group->getItems() as $item) {
            /** @var NavigationItem $item */
            $label = $item->getLabel();
            $label = $label instanceof Htmlable ? $label->toHtml() : $label;
            $rows[] = [
                'group' => $group->getLabel() === null ? null : (string) $group->getLabel(),
                'label' => trim(html_entity_decode(strip_tags((string) preg_replace('/<span class="sr-only">.*?<\/span>/', '', $label)), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'url' => $item->getUrl(),
                'locked' => $item->getIcon() === ConsoleMenu::LOCK,
            ];
        }
    }

    return $rows;
}

/**
 * Each page of $pages with a menu group, with what its menu entry must be for the signed-in person.
 *
 * @param  list<class-string<Page>>  $pages
 * @return list<array{group: string, label: string, url: string, locked: bool}>
 */
function cmnExpected(array $pages, string $panel, string $home): array
{
    $rows = [];
    foreach ($pages as $page) {
        if (! $page::shouldRegisterNavigation() || $page::getNavigationGroup() === null) {
            continue;
        }
        $open = $page::canAccess();
        $rows[] = [
            'group' => (string) $page::getNavigationGroup(),
            'label' => (string) $page::getNavigationLabel(),
            'url' => $open ? $page::getUrl(panel: $panel) : $home.ConsoleMenu::ANCHOR,
            'locked' => ! $open,
        ];
    }

    return $rows;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cmn');
    $this->approver = $this->staff('Approver Cmn');
    $this->officer = cmnStaff('officer.cmn@gms.invalid', 'case_officer');
    $this->clerk = cmnStaff('clerk.cmn@gms.invalid', 'intake_clerk');
    $this->auditor = cmnStaff('auditor.cmn@gms.invalid', 'auditor');
    $this->translator = cmnStaff('translator.cmn@gms.invalid', null);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, 'translator', 'locale', 'am', ?, ?)",
        [$this->translator->id, $this->granter, $this->approver],
    );
    $this->nobody = cmnStaff('nobody.cmn@gms.invalid', null);
});

it('keeps every page of the staff menu in its group, open where the person may open it and locked where not', function () {
    $this->actingAs($this->officer);
    $menu = cmnMenu('staff');

    $home = StaffHome::getUrl(panel: 'staff');
    foreach (cmnExpected(StaffPanelProvider::PAGES, 'staff', $home) as $page) {
        expect(array_values(array_filter($menu, fn (array $row): bool => $row['group'] === $page['group'] && $row['label'] === $page['label'])))
            ->toBe([$page]);
    }

    $locked = array_column(array_filter($menu, fn (array $row): bool => $row['locked']), 'label');
    expect($locked)->toContain('Assisted filing', 'Executive dashboard', 'Reports', 'Audit log', 'Data protection')
        ->not->toContain('My work', 'Queues', 'Search', 'Root causes')
        ->and(array_values(array_unique(array_filter(array_column($menu, 'group')))))->toBe(['Work', 'Oversight', 'Assurance']);
});

it('leads a locked entry to the list on the home page that names the roles, never to the page itself', function () {
    StaffSession::start(session()->driver());
    $this->actingAs($this->officer);

    $this->get('/')->assertOk()
        ->assertSeeHtml('href="'.StaffHome::getUrl(panel: 'staff').ConsoleMenu::ANCHOR.'"')
        ->assertSeeHtml('Assisted filing<span class="sr-only"> (not open to you)</span>')
        ->assertDontSeeHtml('href="'.DeskFilingPage::getUrl(panel: 'staff').'"')
        ->assertDontSeeHtml('href="'.ExecutiveDashboardPage::getUrl(panel: 'staff').'"')
        ->assertDontSeeHtml('href="'.AuditLogPage::getUrl(panel: 'admin').'"')
        ->assertSeeHtml('id="console-home-map-title"')
        ->assertSeeHtml('href="'.MyWorkPage::getUrl(panel: 'staff').'"');

    $this->get(DeskFilingPage::getUrl(panel: 'staff'))->assertForbidden();
});

it('shows no lock on a page the person opens', function () {
    $this->actingAs($this->clerk);
    $menu = cmnMenu('staff');

    $desk = array_values(array_filter($menu, fn (array $row): bool => $row['label'] === 'Assisted filing'));
    expect($desk)->toBe([['group' => 'Work', 'label' => 'Assisted filing', 'url' => DeskFilingPage::getUrl(panel: 'staff'), 'locked' => false]]);
});

it('shows a person with no role the whole staff menu, every entry locked but the home and notifications', function () {
    $this->actingAs($this->nobody);
    $menu = cmnMenu('staff');

    $grouped = array_filter($menu, fn (array $row): bool => $row['group'] !== null);
    expect($grouped)->not->toBeEmpty()
        ->and(array_unique(array_column($grouped, 'locked')))->toBe([true])
        ->and(array_column(array_filter($menu, fn (array $row): bool => $row['group'] === null), 'locked'))->each->toBeFalse();
});

it('keeps every page of the admin menu in the order of the admin home, locked where the person cannot open it', function () {
    $this->actingAs($this->auditor);
    $menu = cmnMenu('admin');

    $home = AdminHome::getUrl(panel: 'admin');
    $expected = [];
    foreach (AdminHome::groups() as $pages) {
        $expected = [...$expected, ...cmnExpected(array_keys($pages), 'admin', $home)];
    }
    $grouped = array_values(array_filter($menu, fn (array $row): bool => $row['group'] !== null && $row['group'] !== 'Switch'));

    expect($grouped)->toBe($expected)
        ->and(array_column(array_filter($grouped, fn (array $row): bool => ! $row['locked']), 'label'))
        ->toContain('Audit log', 'Audit integrity')
        ->not->toContain('Users & roles', 'Form builder');
});

it('gives each admin page its place from the admin home, and every admin page a place there', function () {
    $listed = [];
    foreach (AdminHome::groups() as $group => $pages) {
        $place = 0;
        foreach (array_keys($pages) as $page) {
            expect($page::getNavigationGroup())->toBe($group)
                ->and($page::getNavigationSort())->toBe(++$place);
            $listed[] = $page;
        }
    }

    // The home and the user guide (issue #1248) sit above the groups, in no group.
    expect(array_values(array_diff(AdminPanelProvider::PAGES, [AdminHome::class, UserGuidePage::class])))->toEqualCanonicalizing($listed);
});

it('keeps the lock for the entries the person cannot open: no page has it as its own menu icon', function () {
    foreach ([...StaffPanelProvider::PAGES, ...AdminPanelProvider::PAGES] as $page) {
        expect($page::getNavigationIcon())->not->toBe(ConsoleMenu::LOCK, $page);
    }
});

it('names the menu entries as the design does, and the pages keep their titles', function () {
    $this->actingAs($this->translator);
    $menu = cmnMenu('admin');
    $labels = array_column($menu, 'label');

    expect($labels)->toContain('Org directory', 'Users & roles', 'Form builder', 'Templates', 'Retention')
        ->not->toContain('Organisation directory', 'Staff accounts', 'Questionnaires', 'Message templates', 'Retention policies');
});

it('counts the cases in the first queue tab on the Queues entry, and shows no count when it is empty', function () {
    cmnCase('GMS-2019-117201', $this->officer);
    cmnCase('GMS-2019-117202', $this->officer);
    $supervisor = cmnStaff('supervisor.cmn@gms.invalid', 'supervisor');
    DB::statement('SET ROLE gms_staff');
    try {
        $this->actingAs($this->officer);
        expect(QueuesPage::getNavigationBadge())->toBe('2')
            ->and(QueuesPage::getNavigationBadgeTooltip())->toBe('Cases in the My cases tab');

        // A supervisor's first tab is "At risk or breached" (the tab order
        // of issue #1207), empty here.
        $this->actingAs($supervisor);
        expect(QueuesPage::getNavigationBadge())->toBeNull()
            ->and(QueuesPage::getNavigationBadgeTooltip())->toBe('Cases in the At risk or breached tab');

        $this->actingAs($this->auditor);
        expect(QueuesPage::getNavigationBadge())->toBeNull()
            ->and(QueuesPage::getNavigationBadgeTooltip())->toBeNull();
    } finally {
        DB::statement('RESET ROLE');
    }
});
