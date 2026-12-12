<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part k: reopening a closed case (issue #478), T22
| over TransitionCase with a reason (Q167) and a step-up. Fixtures by the
| test superuser; the site itself as gms_staff, so RLS and the rules
| apply. Synthetic staff, offices, cases and texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function croStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cro';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user;
}

/** A case in $office, accepted by $officer, closed $days days ago for $reason. */
function croCase(string $reference, string $office, StaffUser $officer, string $reason, int $days): string
{
    $id = test()->case($reference, $office);
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$id, $office, $officer->id],
    );
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = 'closed', closure_reason = ?, closed_at = now() - make_interval(days => ?) WHERE id = ?",
        [$reason, $days, $id],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** Reads as the test superuser, then goes back to gms_staff. */
function croAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** $user's current authenticator code. */
function croCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

/** @return array{0: string, 1: ?string} the case's state and closure reason */
function croState(string $caseId): array
{
    return croAsOwner(fn () => [
        (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$caseId]),
        DB::scalar('SELECT closure_reason FROM cases.cases WHERE id = ?', [$caseId]),
    ]);
}

/** Reopens $caseId as the person acting, with a fresh code. */
function croReopen(string $caseId, string $reason): Testable
{
    return Livewire::test(CasePage::class, ['case' => $caseId])
        ->mountAction('reopen_case')
        ->setActionData(['reason' => $reason, 'step_up_code' => croCode(test()->supervisor)])
        ->callMountedAction();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cro');
    $this->approver = $this->staff('Approver Cro');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CRO-A', 'Synthetic Office Cro') RETURNING id");
    $this->officer = croStaff('officer.cro@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = croStaff('supervisor.cro@gms.invalid', 'supervisor', $this->office);

    $this->case = croCase('GMS-2019-478001', $this->office, $this->officer, 'resolved', 10);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers reopening a closed case to a supervisor only, with the reasons of Q167', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('reopen_case');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('reopen_case')
        ->assertActionExists('reopen_case', fn (Action $action): bool => $action->getModalDescription() === 'Only to correct an error, within the reopen period. The case goes back to investigation.');

    expect(CasePage::reopenReasons())->toBe([
        'wrong_decision' => 'The decision was wrong',
        'evidence_missed' => 'Evidence was missed',
        'closed_by_mistake' => 'The case was closed by mistake',
        'procedure_not_followed' => 'The procedure was not followed',
    ]);
});

it('reopens the case with a reason and a fresh code, and not without them', function () {
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('reopen_case', data: ['reason' => null, 'step_up_code' => '123456'])
        ->assertHasActionErrors(['reason' => 'required']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('reopen_case', data: ['reason' => 'evidence_missed', 'step_up_code' => '12345'])
        ->assertHasActionErrors(['step_up_code' => 'regex']);
    $code = croCode($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('reopen_case', data: ['reason' => 'evidence_missed', 'step_up_code' => $code === '000000' ? '111111' : '000000'])
        ->assertNotified('That code is not right. Try the newest code.');
    expect(croState($this->case))->toBe(['closed', 'resolved']);

    croReopen($this->case, 'evidence_missed')
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Investigation'])
        ->assertActionHidden('reopen_case');

    expect(croState($this->case))->toBe(['investigation', null])
        ->and(croAsOwner(fn () => DB::select(
            "SELECT actor_ref, data->>'reason_code' AS reason FROM audit.events WHERE case_id = ? AND action = 'case.state_changed' AND data->>'to' = 'investigation'",
            [$this->case],
        )))->toEqual([(object) ['actor_ref' => $this->supervisor->id, 'reason' => 'evidence_missed']]);
});

it('never reopens a withdrawn case', function () {
    DB::statement('RESET ROLE');
    $withdrawn = croCase('GMS-2019-478002', $this->office, $this->officer, 'withdrawn', 10);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->supervisor);

    croReopen($withdrawn, 'closed_by_mistake')->assertNotified('Not changed');

    expect(croState($withdrawn))->toBe(['closed', 'withdrawn']);
});

it('refuses once the reopen period has ended', function () {
    DB::statement('RESET ROLE');
    $old = croCase('GMS-2019-478003', $this->office, $this->officer, 'resolved', 120);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->supervisor);

    croReopen($old, 'wrong_decision')->assertNotified('Not changed');

    expect(croState($old))->toBe(['closed', 'resolved']);
});
