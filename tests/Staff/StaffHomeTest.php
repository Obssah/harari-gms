<?php

use App\Filament\Admin\Pages\AuditLogPage;
use App\Filament\Admin\Pages\SubjectRequestsPage;
use App\Filament\Pages\DeskFilingPage;
use App\Filament\Pages\MyWorkPage;
use App\Filament\Pages\StaffHome;
use App\Filament\Support\ConsoleHome;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The staff home (issue #1155): C02 of the Gate D prototype on the start
| page, and a part for each other kind of work the person's roles give,
| each read through the action its own page uses. Fixtures by the test
| superuser; the site itself as gms_staff, so RLS applies. Synthetic staff
| and cases only.
*/

const SHM_OFFICE = '00000000-0000-7000-8000-000000001155';

/** A staff member who can sign in, with $role (if any) in force in SHM_OFFICE. */
function shmStaff(string $email, ?string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Meron '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-shm';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    if ($role !== null) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
            [$user->id, $role, SHM_OFFICE, test()->granter, test()->approver],
        );
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, SHM_OFFICE]);
    }

    return $user->refresh();
}

/** A case registered $daysAgo days ago (its clocks start then), in $state, accepted by $officer. */
function shmCase(string $reference, string $state, int $daysAgo, ?StaffUser $officer): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, lead_office_id, created_at, state_changed_at)
         VALUES (?, ?, now() - make_interval(days => ?), now() - make_interval(days => ?)) RETURNING id',
        [$reference, SHM_OFFICE, $daysAgo, $daysAgo],
    );
    DB::update('UPDATE cases.cases SET state = ?, state_changed_at = now() - make_interval(days => ?) WHERE id = ?', [$state, $daysAgo - 1, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, CASE WHEN ? THEN clock_timestamp() END)',
        [$id, SHM_OFFICE, $officer?->id, $officer !== null],
    );

    return $id;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Shm');
    $this->approver = $this->staff('Approver Shm');
    $this->officer = shmStaff('officer.shm@gms.invalid', 'case_officer');
    $this->supervisor = shmStaff('supervisor.shm@gms.invalid', 'supervisor');
    $this->clerk = shmStaff('clerk.shm@gms.invalid', 'intake_clerk');
    $this->viewer = shmStaff('viewer.shm@gms.invalid', 'president_office_viewer');
    $this->auditor = shmStaff('auditor.shm@gms.invalid', 'auditor');
    $this->nobody = shmStaff('nobody.shm@gms.invalid', null);

    // resolution at risk, an interim reply due; on track; breached, an interim reply due
    shmCase('GMS-2019-115501', 'investigation', 18, $this->officer);
    shmCase('GMS-2019-115502', 'investigation', 3, $this->officer);
    shmCase('GMS-2019-115503', 'investigation', 25, $this->officer);
    $escalated = shmCase('GMS-2019-115505', 'investigation', 25, null);
    $event = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at)
         VALUES (?, 0, 1, 'threshold', 'at_risk', now() - interval '1 day') RETURNING id",
        [$escalated],
    );
    DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, 1)', [$event, $this->supervisor->id]);
    DB::update('UPDATE cases.cases SET escalation_level = 1 WHERE id = ?', [$escalated]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is the start page of the staff console, open to every member of staff who has signed in', function (string $who) {
    StaffSession::start(session()->driver());

    $this->actingAs($this->{$who})->get('/')->assertOk()->assertSee('Good ', false);
    expect(Filament::getPanel('staff')->getPages())->toContain(StaffHome::class)
        ->and(Filament::getPanel('staff')->getWidgets())->toBe([]);
})->with(['officer', 'clerk', 'auditor', 'nobody']);

it('shows a case officer the four counters of C02 and what needs action today, breached first', function () {
    $this->actingAs($this->officer);

    Livewire::test(StaffHome::class)
        ->assertSee('Case officer')
        ->assertSeeInOrder(['My cases: 3', 'Due within 2 working days: ', 'At risk: 1', 'Breached: 1', 'Awaiting citizen: 0'])
        ->assertSeeInOrder(['Needs action today', 'GMS-2019-115503', 'Breached', 'GMS-2019-115501', 'At risk', 'Recent activity'])
        ->assertSee('Your queues')
        ->assertDontSee('GMS-2019-115502')
        ->assertDontSee('No case work is given to you yet');
});

it('shows a supervisor the case escalated to them, with its level', function () {
    $this->actingAs($this->supervisor);

    Livewire::test(StaffHome::class)
        ->assertSeeInOrder(['Needs action today', 'GMS-2019-115505', 'Escalated L1'])
        ->assertSee('Help asked of your office')
        ->assertDontSee('GMS-2019-115503');
});

it('shows an intake clerk the front desk, and no case counters', function () {
    $this->actingAs($this->clerk);

    Livewire::test(StaffHome::class)
        ->assertSee('Intake clerk')
        ->assertSee('Front desk')
        ->assertSee('File for a visitor')
        ->assertDontSee('Needs action today')
        ->assertDontSee('GMS-2019-1155');
});

it('shows the President\'s Office viewer the oversight pages as links, and no case', function () {
    $this->actingAs($this->viewer);

    Livewire::test(StaffHome::class)
        ->assertSee('Oversight')
        ->assertSee('Executive dashboard')
        ->assertSee('Office scorecards')
        ->assertDontSee('Needs action today')
        ->assertDontSee('GMS-2019-1155');
});

it('tells someone with no role so in plain words, and shows no case data', function () {
    $this->actingAs($this->nobody);

    Livewire::test(StaffHome::class)
        ->assertSee('Signed in. No role is given to you yet.')
        ->assertSee('No case work is given to you yet')
        ->assertDontSee('Go to the admin console')
        ->assertDontSee('Needs action today')
        ->assertSee('Everything in this console')
        ->assertDontSee('GMS-2019-1155');
});

it('points someone who holds only an admin role to the admin console', function () {
    StaffSession::start(session()->driver());
    $this->actingAs($this->auditor);

    Livewire::test(StaffHome::class)
        ->assertSee('Auditor')
        ->assertSee('No case work is given to you yet')
        ->assertSee('Go to the admin console')
        ->assertDontSee('GMS-2019-1155');

    $this->get('/')->assertOk()->assertSee('Admin console');
});

it('offers no admin console in the user menu to someone the admin panel would refuse', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/')->assertOk()->assertDontSee('Admin console');
});

it('shows the whole staff menu on the home, a link for each page the person may open and the roles for the rest', function () {
    $this->actingAs($this->officer);

    Livewire::test(StaffHome::class)
        ->assertSeeInOrder(['Everything in this console', 'Work', 'My work', 'Queues', 'Search', 'Assisted filing', 'for Intake clerk',
            'Oversight', 'Executive dashboard', 'for President&#039;s Office viewer, Office head', 'Root causes',
            'Assurance', 'Audit log', 'for Auditor, Data protection officer'], false)
        ->assertSeeHtml('href="'.MyWorkPage::getUrl(panel: 'staff').'"')
        ->assertDontSeeHtml('href="'.DeskFilingPage::getUrl(panel: 'staff').'"')
        ->assertDontSeeHtml('href="'.AuditLogPage::getUrl(panel: 'admin').'"')
        ->assertSee('Open a case by its number in Case workspace, or from a case in Queues, Search or My work.');
});

it('links an auditor from the staff home and menu to the audit log in the admin console', function () {
    StaffSession::start(session()->driver());
    $this->actingAs($this->auditor);

    Livewire::test(StaffHome::class)->assertSeeHtml('href="'.AuditLogPage::getUrl(panel: 'admin').'"');
    $this->get('/')->assertOk()->assertSee('Audit log')->assertSee('Data protection');
});

it('shows the audit log and data protection in the staff menu only to those the pages open for', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/')->assertOk()
        ->assertDontSeeHtml('href="'.AuditLogPage::getUrl(panel: 'admin').'"')
        ->assertDontSeeHtml('href="'.SubjectRequestsPage::getUrl(panel: 'admin').'"');
});

it('greets by the hour in Addis Ababa, with the first name only', function () {
    expect(ConsoleHome::greeting('Meron Tesfaye', CarbonImmutable::parse('2026-12-25 05:00:00 UTC')))->toBe('Good morning, Meron')
        ->and(ConsoleHome::greeting('Meron Tesfaye', CarbonImmutable::parse('2026-12-25 12:00:00 UTC')))->toBe('Good afternoon, Meron')
        ->and(ConsoleHome::greeting('Meron Tesfaye', CarbonImmutable::parse('2026-12-25 16:00:00 UTC')))->toBe('Good evening, Meron')
        ->and(ConsoleHome::greeting('  ', CarbonImmutable::parse('2026-12-25 05:00:00 UTC')))->toBe('Good morning');
});

it('names the roles in words, each once', function () {
    expect(ConsoleHome::roles(['case_officer', 'administrator', 'case_officer', 'president_office_viewer']))
        ->toBe(['Case officer', 'Administrator', 'President\'s Office viewer']);
});

it('lists each case once in what needs action today, the most urgent reason first, at most six', function () {
    $row = fn (string $ref, string $health): array => ['reference' => $ref, 'url' => '/cases/'.$ref, 'clock' => 'Resolution', 'due' => '2026-12-2'.$ref[-1].' 10:00', 'health' => ucfirst(str_replace('_', ' ', $health)), 'health_key' => $health];
    $work = [
        'clocks' => [$row('A1', 'at_risk'), $row('B2', 'breached'), $row('C3', 'on_track'), $row('D4', 'at_risk'), $row('E5', 'at_risk'), $row('F6', 'at_risk'), $row('G7', 'at_risk'), $row('H8', 'at_risk')],
        'interim' => [$row('B2', 'breached'), $row('J9', 'at_risk')],
        'queues' => [],
        'escalations' => [],
    ];

    $today = StaffHome::today($work);

    expect(array_column($today['rows'], 'reference'))->toBe(['B2', 'A1', 'D4', 'E5', 'F6', 'G7'])
        ->and($today['rows'][0]['tone'])->toBe('danger')
        ->and($today['more'])->toBe(2);
});

it('counts the cases due within two working days once each, and not those past their due day (screen C02)', function () {
    $row = fn (string $case, string $due, string $health): array => ['case_id' => $case, 'due_at' => $due, 'health_key' => $health];
    $left = ['2026-12-28' => 0, '2026-12-29' => 1, '2026-12-30' => 2, '2026-12-31' => 3, '2026-12-24' => -2];
    $daysLeft = fn (string $due): int => $left[substr($due, 0, 10)];

    expect(StaffHome::dueSoon([
        $row('a', '2026-12-28 17:00:00+03', 'at_risk'),
        $row('a', '2026-12-29 17:00:00+03', 'at_risk'),
        $row('b', '2026-12-30 17:00:00+03', 'on_track'),
        $row('c', '2026-12-31 17:00:00+03', 'on_track'),
        $row('d', '2026-12-24 17:00:00+03', 'breached'),
        $row('e', '2026-12-29 17:00:00+03', 'breached'),
    ], $daysLeft))->toBe(2)
        ->and(StaffHome::dueSoon([], $daysLeft))->toBe(0);
});

it('names each case\'s category in what needs action today, and dates in both calendars (screen C02)', function () {
    DB::statement('RESET ROLE');
    $category = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('shm_water', 'Synthetic water') RETURNING id");
    DB::update("UPDATE cases.cases SET category_id = ? WHERE reference = 'GMS-2019-115503'", [$category]);
    $due = (string) DB::scalar("SELECT sla.clock_due_at(k, now()) FROM sla.case_clocks k JOIN cases.cases c ON c.id = k.case_id WHERE c.reference = 'GMS-2019-115503' AND k.kind = 'resolution' AND k.stopped_at IS NULL");
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    $both = MyWorkPage::bothCalendars($due);
    expect($both)->toContain(' EC (')->toBe(app(EthiopianCalendar::class)->format(CarbonImmutable::parse($due)->setTimezone(EthiopianCalendar::timezone()), withTime: true));

    Livewire::test(StaffHome::class)
        ->assertSeeInOrder(['Needs action today', 'Category', 'GMS-2019-115503', 'Synthetic water', 'Resolution', $both, 'Breached', 'GMS-2019-115501', 'Not chosen yet', 'At risk']);
    Livewire::test(MyWorkPage::class)
        ->assertSeeInOrder(['My deadlines', 'Category', 'GMS-2019-115503', 'Synthetic water', 'Investigation', 'Resolution', $both]);
});
