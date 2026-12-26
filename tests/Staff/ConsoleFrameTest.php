<?php

use App\Actions\Messaging\CountUnreadStaffNotices;
use App\Actions\Messaging\MarkStaffNoticesSeen;
use App\Filament\Admin\Pages\AdminHome;
use App\Filament\Pages\NotificationsPage;
use App\Filament\Pages\SearchPage;
use App\Filament\Support\ConsoleHome;
use App\Filament\Support\ConsoleTopbar;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The console's top bar as the Gate D prototype draws it (issue #1175):
| the search box for those Search opens for, with the words handed over in
| the browser and never in an address; the Ethiopian date; "2FA on"; the
| bell with the unread count (Q178), also on the Notifications entry; and
| the name with the first role in force. Fixtures by the test superuser;
| the site as gms_staff. Synthetic staff and cases only.
*/

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function cfrOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** A staff member who can sign in, with $role in force: in the test office for case roles, region-wide for the rest. */
function cfrStaff(string $email, ?string $role, ?string $office = null): StaffUser
{
    $user = new StaffUser(['name' => 'Selam '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cfr';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    if ($role !== null) {
        DB::insert(
            'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$user->id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
        );
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);
    }

    return $user->refresh();
}

/** An escalation alert to $to on a new case of the test office that $to accepted, $hoursAgo hours ago. */
function cfrAlert(string $reference, StaffUser $to, int $hoursAgo): void
{
    $case = test()->case($reference, test()->office);
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$case, test()->office, $to->id]);
    $event = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at)
         VALUES (?, 0, 1, 'threshold', 'at_risk', now() - make_interval(hours => ?)) RETURNING id",
        [$case, $hoursAgo],
    );
    DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, 1)', [$event, $to->id]);
}

/** The top bar's HTML on the page at $url. */
function cfrTopbar(string $url): string
{
    StaffSession::start(session()->driver());
    $html = (string) test()->get($url)->assertOk()->getContent();
    // The bar holds no other div, so it ends at the first closing one.
    expect(preg_match('/<div class="console-topbar">.*?<\/div>/s', $html, $m))->toBe(1);

    return $m[0];
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cfr');
    $this->approver = $this->staff('Approver Cfr');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CFR-A', 'Synthetic Office Cfr') RETURNING id");
    $this->officer = cfrStaff('officer.cfr@gms.invalid', 'case_officer', $this->office);
    $this->clerk = cfrStaff('clerk.cfr@gms.invalid', 'intake_clerk', $this->office);
    $this->admin = cfrStaff('admin.cfr@gms.invalid', 'administrator');
    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('shows the prototype\'s top bar on a staff page: search box, Ethiopian date, 2FA, bell, name and role', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    $bar = cfrTopbar('/');

    expect($bar)->toContain('placeholder="Search case number or words…"')
        ->toContain('action="'.SearchPage::getUrl(panel: 'staff').'"')
        ->toContain(ConsoleHome::today())
        ->toContain('2FA on')
        ->not->toContain('passkey')
        ->toContain('href="'.NotificationsPage::getUrl(panel: 'staff').'"')
        ->toContain('aria-label="Notifications, none unread"')
        ->toContain('<b>Selam officer.cfr@gms.invalid</b>')
        ->toContain('Case officer, Synthetic Office Cfr');
});

it('never puts the search words in an address: the field has no name, and the words go through sessionStorage', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    $bar = cfrTopbar('/');
    expect(preg_match('/<form class="console-topbar-search".*?<\/form>/s', $bar, $form))->toBe(1)
        ->and($form[0])->not->toContain(' name=')
        ->toContain("sessionStorage.setItem('".ConsoleTopbar::SEARCH_KEY."', q.trim())")
        ->toContain('maxlength="'.SearchPage::MAX_LENGTH.'"');

    StaffSession::start(session()->driver());
    $this->get(SearchPage::getUrl(panel: 'staff'))->assertOk()
        ->assertSeeHtml("sessionStorage.getItem('".ConsoleTopbar::SEARCH_KEY."')")
        ->assertSeeHtml("\$wire.set('tableSearch', q)");
});

it('shows no search box to someone Search does not open', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    expect(cfrTopbar('/'))->not->toContain('console-topbar-search')
        ->toContain('Intake clerk, Synthetic Office Cfr')
        ->toContain('2FA on');
});

it('shows the same top bar in the admin console, with no search box for an administrator', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    expect(cfrTopbar(AdminHome::getUrl(panel: 'admin')))->not->toContain('console-topbar-search')
        ->toContain('Administrator, region-wide')
        ->toContain('href="'.NotificationsPage::getUrl(panel: 'staff').'"')
        ->toContain(ConsoleHome::today());
});

it('counts the unread items and alerts as the notification centre does, on the bell and the menu, and forgets the count once all are seen', function () {
    cfrAlert('HR-2026-CFR01', $this->officer, 3);
    cfrAlert('HR-2026-CFR02', $this->officer, 1);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    $count = app(CountUnreadStaffNotices::class);
    expect($count->handle($this->officer))->toBe(2)
        ->and(Livewire::test(NotificationsPage::class)->instance()->centre()['unread'])->toBe(2)
        ->and(NotificationsPage::getNavigationBadge())->toBe('2')
        ->and(cfrTopbar('/'))->toContain('aria-label="Notifications, 2 unread"')
        ->toContain('<span class="console-topbar-bell-count" aria-hidden="true">2</span>');

    // Remembered for a minute: a new item shows on the next minute's pages.
    cfrOwner(fn () => cfrAlert('HR-2026-CFR03', $this->officer, 0));
    expect($count->handle($this->officer))->toBe(2);

    app(MarkStaffNoticesSeen::class)->handle($this->officer);
    expect($count->handle($this->officer))->toBe(0)
        ->and(NotificationsPage::getNavigationBadge())->toBeNull();
});

it('shows a count of 1 to 99 as it is, past 99 as 99+, and none for 0', function () {
    expect(ConsoleTopbar::badge(0))->toBeNull()
        ->and(ConsoleTopbar::badge(1))->toBe('1')
        ->and(ConsoleTopbar::badge(99))->toBe('99')
        ->and(ConsoleTopbar::badge(100))->toBe('99+');
});

it('names a role with the office, the language or the reach it is for', function () {
    expect(ConsoleTopbar::describe(['role' => 'case_officer', 'scope' => 'office', 'office' => 'Regional Water Bureau', 'locale' => null]))->toBe('Case officer, Regional Water Bureau')
        ->and(ConsoleTopbar::describe(['role' => 'translator', 'scope' => 'locale', 'office' => null, 'locale' => 'am']))->toBe('Translator, Amharic')
        ->and(ConsoleTopbar::describe(['role' => 'triage_officer', 'scope' => 'region', 'office' => null, 'locale' => null]))->toBe('Triage officer, region-wide')
        ->and(ConsoleTopbar::describe(['role' => 'independent_queue_handler', 'scope' => 'independent_queue', 'office' => null, 'locale' => null]))->toBe('Independent queue handler, independent queue')
        ->and(ConsoleTopbar::describe(['role' => 'supervisor', 'scope' => 'unit', 'office' => null, 'locale' => null]))->toBe('Supervisor');
});
