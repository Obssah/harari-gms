<?php

use App\Domain\Cases\CaseQueue;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C02 My work page (issue #452), over ShowMyWork (#303, Q112).
| Fixtures by the test superuser; the site itself as gms_staff, so RLS and
| the exclusion set apply. Synthetic staff and cases only.
*/

const MWP_OFFICE = '00000000-0000-7000-8000-0000000452a1';

/** A staff member who can sign in, with one role in force in MWP_OFFICE. */
function mwpStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-mwp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, MWP_OFFICE, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, MWP_OFFICE]);

    return $user->refresh();
}

/** A case registered $daysAgo days ago (its clocks start then), in $state, accepted by $officer. */
function mwpCase(string $reference, string $state, int $daysAgo, ?StaffUser $officer): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, lead_office_id, created_at, state_changed_at)
         VALUES (?, ?, now() - make_interval(days => ?), now() - make_interval(days => ?)) RETURNING id',
        [$reference, MWP_OFFICE, $daysAgo, $daysAgo],
    );
    DB::update('UPDATE cases.cases SET state = ?, state_changed_at = now() - make_interval(days => ?) WHERE id = ?', [$state, $daysAgo - 1, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, CASE WHEN ? THEN clock_timestamp() END)',
        [$id, MWP_OFFICE, $officer?->id, $officer !== null],
    );

    return $id;
}

/** The case's running $kind clock: due time in both calendars (Addis Ababa) and the share used, as the page shows them. */
function mwpClock(string $reference, string $kind): object
{
    $clock = DB::selectOne(
        "SELECT sla.clock_due_at(k, now())::text AS due_at,
                to_char(round(sla.clock_used_pct(k, now()), 1), 'FM9990.0') || '%' AS used
         FROM sla.case_clocks k JOIN cases.cases c ON c.id = k.case_id
         WHERE c.reference = ? AND k.kind = ? AND k.stopped_at IS NULL",
        [$reference, $kind],
    );

    return (object) ['due' => MyWorkPage::bothCalendars($clock->due_at), 'used' => $clock->used];
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Mwp');
    $this->approver = $this->staff('Approver Mwp');
    $this->officer = mwpStaff('officer.mwp@gms.invalid', 'case_officer');
    $this->supervisor = mwpStaff('supervisor.mwp@gms.invalid', 'supervisor');
    $this->triage = mwpStaff('triage.mwp@gms.invalid', 'triage_officer');
    $this->auditor = mwpStaff('auditor.mwp@gms.invalid', 'auditor');

    // resolution at risk, an interim reply due; resolution on track; resolution breached
    mwpCase('GMS-2019-452001', 'investigation', 18, $this->officer);
    mwpCase('GMS-2019-452002', 'investigation', 3, $this->officer);
    mwpCase('GMS-2019-452003', 'investigation', 25, $this->officer);
    mwpCase('GMS-2019-452004', 'assigned', 1, null);
    $escalated = mwpCase('GMS-2019-452005', 'investigation', 25, null);
    $event = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at)
         VALUES (?, 0, 1, 'threshold', 'at_risk', now() - interval '1 day') RETURNING id",
        [$escalated],
    );
    DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, 1)', [$event, $this->supervisor->id]);
    DB::update('UPDATE cases.cases SET escalation_level = 1 WHERE id = ?', [$escalated]);
    $this->clocks = [
        'at_risk' => mwpClock('GMS-2019-452001', 'resolution'),
        'on_track' => mwpClock('GMS-2019-452002', 'resolution'),
        'breached' => mwpClock('GMS-2019-452003', 'resolution'),
    ];
    $this->since = MyWorkPage::bothCalendars((string) DB::scalar('SELECT state_changed_at::text FROM cases.cases WHERE id = ?', [$escalated]));

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for case officers, independent queue handlers, triage officers, supervisors and office heads', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return MyWorkPage::canAccess();
    })->call($this);

    expect([$who($this->officer), $who($this->supervisor), $who($this->triage), $who($this->auditor)])->toBe([true, true, true, false])
        ->and(MyWorkPage::ROLES)->toBe(['case_officer', 'independent_queue_handler', 'triage_officer', 'supervisor', 'office_head']);
});

it('serves the page to an officer', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/my-work')->assertOk()->assertSee('My work')->assertSee('GMS-2019-452001');
});

it('refuses the page over HTTP to an auditor', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->auditor)->get('/my-work')->assertForbidden();
});

it('shows my deadlines soonest first, with the share used and the health, in Addis Ababa time', function () {
    $this->actingAs($this->officer);

    Livewire::test(MyWorkPage::class)
        ->assertSeeInOrder(['My deadlines', 'GMS-2019-452003', 'GMS-2019-452001', 'GMS-2019-452002', 'Escalated to me'])
        ->assertSeeInOrder(['GMS-2019-452003', 'Investigation', 'Resolution', $this->clocks['breached']->due, $this->clocks['breached']->used, 'Breached'])
        ->assertSeeInOrder(['GMS-2019-452001', 'Investigation', 'Resolution', $this->clocks['at_risk']->due, $this->clocks['at_risk']->used, 'At risk'])
        ->assertSeeInOrder(['GMS-2019-452002', 'Investigation', 'Resolution', $this->clocks['on_track']->due, $this->clocks['on_track']->used, 'On track'])
        ->assertDontSee('GMS-2019-452004')
        ->assertDontSee('GMS-2019-452005');
});

it('lists the interim replies due, and the count of each queue tab the person may open', function () {
    DB::statement('RESET ROLE');
    $breached = CasePage::urlFor((string) DB::scalar("SELECT id FROM cases.cases WHERE reference = 'GMS-2019-452003'"));
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(MyWorkPage::class)
        ->assertSeeInOrder(['Interim replies due', 'GMS-2019-452003', $this->clocks['breached']->due, 'Breached', 'GMS-2019-452001', 'At risk', 'My deadlines'])
        ->assertSeeInOrder(['Interim replies due', 'href="'.$breached.'"', 'My deadlines', 'href="'.$breached.'"', 'Escalated to me'], false)
        ->assertSeeInOrder(['Queues', 'My cases: 3', 'Not accepted: 1', 'Awaiting citizen: 0', 'On hold, review due: 0', 'At risk or breached: 3', 'Interim replies due'])
        ->assertDontSee('Escalated to me: ')
        ->assertSee('Nothing is escalated to you.');
});

it('lists the cases escalated to a supervisor, with the level and since when', function () {
    $this->actingAs($this->supervisor);

    Livewire::test(MyWorkPage::class)
        ->assertSee('Escalated to me: 1')
        ->assertSee('Approvals: 0')
        ->assertSeeInOrder(['Escalated to me', 'GMS-2019-452005', 'Investigation', 'L1', $this->since])
        ->assertSee('No deadline is running on your cases.')
        ->assertSee('No interim reply is due.');
});

it('says so when a triage officer has nothing of their own', function () {
    $this->actingAs($this->triage);

    Livewire::test(MyWorkPage::class)
        ->assertSee('Triage: 0')
        ->assertSee('Suspected spam: 0')
        ->assertDontSee('My cases:')
        ->assertSee('No deadline is running on your cases.')
        ->assertSee('Nothing is escalated to you.');
});

it('names the states, deadlines, health and queues in words', function () {
    expect(MyWorkPage::state('awaiting_citizen'))->toBe('Awaiting citizen')
        ->and(MyWorkPage::time('2026-12-12 09:30:00+00'))->toBe('2026-12-12 12:30')
        ->and([MyWorkPage::share(50), MyWorkPage::share(66.66), MyWorkPage::share(112.04)])->toBe(['50.0%', '66.7%', '112.0%'])
        ->and(MyWorkPage::clocks())->toBe(['first_response' => 'First response', 'resolution' => 'Resolution', 'appeal' => 'Appeal'])
        ->and(MyWorkPage::healths())->toBe(['on_track' => 'On track', 'at_risk' => 'At risk', 'breached' => 'Breached'])
        ->and(array_keys(MyWorkPage::queues()))->toBe(array_map(fn ($q) => $q->value, CaseQueue::cases()))
        ->and(array_values(MyWorkPage::queues()))->toBe(['Triage', 'My cases', 'Not accepted', 'Awaiting citizen', 'On hold, review due', 'At risk or breached', 'Escalated to me', 'Approvals', 'Appeals', 'Independent queue', 'Suspected spam']);
});

it('shows each queue as a tile, marked busy when it holds cases and alert when they need action soon', function () {
    $this->actingAs($this->officer);

    Livewire::test(MyWorkPage::class)->assertSeeInOrder([
        '<li class="console-stat console-stat-busy">', '>3<', 'My cases',
        '<li class="console-stat console-stat-busy">', '>1<', 'Not accepted',
        '<li class="console-stat">', '>0<', 'Awaiting citizen',
        '<li class="console-stat">', '>0<', 'On hold, review due',
        '<li class="console-stat console-stat-alert console-stat-busy">', '>3<', 'At risk or breached',
    ], false);
});
