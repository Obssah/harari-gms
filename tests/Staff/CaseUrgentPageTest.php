<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part c: the urgent flag and manual escalation
| (issue #462), over SetUrgent, ClearUrgent (#192, Q64) and
| EscalateManually (#194, Q65). Fixtures by the test superuser; the site
| itself as gms_staff, so RLS and the role rules apply. Synthetic staff,
| offices, cases and reasons only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cupStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cup';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** Runs $read as the test superuser and goes back to gms_staff. */
function cupAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cup');
    $this->approver = $this->staff('Approver Cup');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CUP-A', 'Synthetic Office Cup') RETURNING id");
    $this->officer = cupStaff('officer.cup@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = cupStaff('supervisor.cup@gms.invalid', 'supervisor', $this->office);

    $this->case = $this->case('GMS-2019-462001', $this->office);
    $this->urgent = $this->case('GMS-2019-462002', $this->office);
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->urgent]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers to mark a case urgent, or to remove the flag, as the case is', function () {
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('urgent')
        ->assertActionHidden('not_urgent')
        ->assertActionVisible('escalate')
        ->assertActionVisible('note');

    Livewire::test(CasePage::class, ['case' => $this->urgent])
        ->assertActionHidden('urgent')
        ->assertActionVisible('not_urgent')
        ->assertActionVisible('escalate');
});

it('marks the case urgent with a reason, and shows it at once', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Urgent', 'No', 'Escalation level'])
        ->callAction('urgent', data: ['reason' => '  Synthetic: the water point serves a clinic.  '])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Urgent', 'Yes', 'Escalation level'])
        ->assertActionHidden('urgent')
        ->assertActionVisible('not_urgent');

    expect(cupAsOwner(fn () => [
        DB::scalar('SELECT is_urgent FROM cases.cases WHERE id = ?', [$this->case]),
        DB::select('SELECT urgent, reason, changed_by, changed_role FROM cases.urgency_changes WHERE case_id = ?', [$this->case]),
        DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'case.urgent_set' AND case_id = ? AND actor_ref = ?", [$this->case, $this->officer->id]),
    ]))->toEqual([
        true,
        [(object) ['urgent' => true, 'reason' => 'Synthetic: the water point serves a clinic.', 'changed_by' => $this->officer->id, 'changed_role' => 'case_officer']],
        1,
    ]);
});

it('asks for a reason of 10 to 2000 characters', function () {
    $this->actingAs($this->officer);

    $try = fn (string $action, string $reason) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction($action, data: ['reason' => $reason]);

    $try('urgent', '')->assertHasActionErrors(['reason' => 'required']);
    $try('urgent', 'Too short')->assertHasActionErrors(['reason' => 'min']);
    $try('urgent', str_repeat('a', 2001))->assertHasActionErrors(['reason' => 'max']);
    $try('escalate', '')->assertHasActionErrors(['reason' => 'required']);
    $try('escalate', 'Too short')->assertHasActionErrors(['reason' => 'min']);
    $try('escalate', str_repeat('a', 2001))->assertHasActionErrors(['reason' => 'max']);
    $try('urgent', str_repeat('a', 2000))->assertHasNoActionErrors()->assertNotified('Saved');

    expect(cupAsOwner(fn () => DB::scalar('SELECT count(*) FROM cases.urgency_changes WHERE case_id = ?', [$this->case])))->toBe(1);
});

it('keeps the dialog open when an officer tries to remove the flag', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->urgent])
        ->callAction('not_urgent', data: ['reason' => 'Synthetic: no longer urgent.'])
        ->assertNotified('Not changed')
        ->assertActionMounted('not_urgent');

    expect(cupAsOwner(fn () => DB::scalar('SELECT is_urgent FROM cases.cases WHERE id = ?', [$this->urgent])))->toBeTrue();
});

it('lets a supervisor remove the flag with a reason', function () {
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->urgent])
        ->callAction('not_urgent', data: ['reason' => 'Synthetic: the clinic has another water point.'])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Urgent', 'No', 'Escalation level'])
        ->assertActionVisible('urgent')
        ->assertActionHidden('not_urgent');

    expect(cupAsOwner(fn () => [
        DB::scalar('SELECT is_urgent FROM cases.cases WHERE id = ?', [$this->urgent]),
        DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'case.urgent_cleared' AND case_id = ? AND actor_ref = ?", [$this->urgent, $this->supervisor->id]),
    ]))->toEqual([false, 1]);
});

it('keeps the dialog open when the case is closed', function () {
    cupAsOwner(function () {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now() WHERE id = ?", [$this->case]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    });
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('urgent', data: ['reason' => 'Synthetic: too late for this.'])
        ->assertNotified('Not changed')
        ->assertActionMounted('urgent');

    expect(cupAsOwner(fn () => DB::scalar('SELECT count(*) FROM cases.urgency_changes WHERE case_id = ?', [$this->case])))->toBe(0);
});

it('escalates the case one level above the person, and shows the new level at once', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Escalation level', 'L0'])
        ->callAction('escalate', data: ['reason' => '  Synthetic: the woreda office does not answer.  '])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Escalation level', 'L1']);

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('escalate', data: ['reason' => 'Synthetic: still no answer after a week.'])
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Escalation level', 'L2']);

    expect(cupAsOwner(fn () => [
        DB::scalar('SELECT escalation_level FROM cases.cases WHERE id = ?', [$this->case]),
        DB::select('SELECT m.reason, m.escalated_by, m.escalated_role, e.level FROM sla.manual_escalations m JOIN sla.escalation_events e ON e.id = m.event_id WHERE e.case_id = ? ORDER BY e.level', [$this->case]),
        DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'sla.escalated_manually' AND case_id = ?", [$this->case]),
    ]))->toEqual([
        2,
        [
            (object) ['reason' => 'Synthetic: the woreda office does not answer.', 'escalated_by' => $this->officer->id, 'escalated_role' => 'case_officer', 'level' => 1],
            (object) ['reason' => 'Synthetic: still no answer after a week.', 'escalated_by' => $this->supervisor->id, 'escalated_role' => 'supervisor', 'level' => 2],
        ],
        2,
    ]);
});

it('keeps the dialog open when the case is already at the top of the ladder', function () {
    cupAsOwner(fn () => DB::update('UPDATE cases.cases SET escalation_level = 3 WHERE id = ?', [$this->case]));
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('escalate', data: ['reason' => 'Synthetic: escalate once more.'])
        ->assertNotified('Not changed')
        ->assertActionMounted('escalate');

    expect(cupAsOwner(fn () => DB::scalar('SELECT count(*) FROM sla.escalation_events WHERE case_id = ?', [$this->case])))->toBe(0);
});
