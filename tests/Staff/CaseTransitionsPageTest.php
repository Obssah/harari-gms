<?php

use App\Actions\Cases\ListCaseTransitions;
use App\Domain\Cases\CaseNotFound;
use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part d: the state changes that need only a
| confirmation (issue #464), over ListCaseTransitions and TransitionCase.
| Fixtures by the test superuser; the site itself as gms_staff, so RLS
| and the transition rules apply. Synthetic staff, offices and cases only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function ctrStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-ctr';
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

/** A case in $state in $office, accepted by $officer when one is given. */
function ctrCase(string $reference, string $state, string $office, ?StaffUser $officer = null): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    if ($officer !== null) {
        DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
        DB::insert(
            'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
            [$id, $office, $officer->id],
        );
    }

    return $id;
}

/** Runs $read as the test superuser and goes back to gms_staff. */
function ctrAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ctr');
    $this->approver = $this->staff('Approver Ctr');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CTR-A', 'Synthetic Office Ctr') RETURNING id");
    $this->triage = ctrStaff('triage.ctr@gms.invalid', 'triage_officer', $this->office);
    $this->officer = ctrStaff('officer.ctr@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = ctrStaff('supervisor.ctr@gms.invalid', 'supervisor', $this->office);

    $this->registered = ctrCase('GMS-2019-464001', 'registered', $this->office);
    $this->assigned = ctrCase('GMS-2019-464002', 'assigned', $this->office);
    $this->onHold = ctrCase('GMS-2019-464003', 'on_hold', $this->office, $this->officer);
    $this->open = ctrCase('GMS-2019-464005', 'investigation', $this->office, $this->officer);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lists the state changes the person may offer from the case\'s state, in their role', function () {
    $list = app(ListCaseTransitions::class);

    expect($list->handle($this->triage, $this->registered))->toBe([
        ['action' => 'start_triage', 'code' => 'T2', 'role' => 'triage_officer', 'needs_reason' => false, 'needs_office' => false, 'needs_step_up' => false],
        ['action' => 'close_early', 'code' => 'T4', 'role' => 'triage_officer', 'needs_reason' => true, 'needs_office' => false, 'needs_step_up' => false],
    ])->and($list->handle($this->officer, $this->registered))->toBe([])
        ->and($list->handle($this->supervisor, $this->onHold))->toBe([
            ['action' => 'resume_case', 'code' => 'T10', 'role' => 'supervisor', 'needs_reason' => false, 'needs_office' => false, 'needs_step_up' => false],
            ['action' => 'merge_case', 'code' => 'T21', 'role' => 'supervisor', 'needs_reason' => false, 'needs_office' => false, 'needs_step_up' => true],
        ])->and(array_map(fn (array $t): array => [$t['code'], $t['needs_reason'], $t['needs_office'], $t['needs_step_up']], $list->handle($this->supervisor, $this->open)))->toBe([
            ['T6', true, true, false], ['T9', true, false, false], ['T21', false, false, true],
        ])->and($list->handle($this->officer, $this->onHold))->toBe([
            ['action' => 'resume_case', 'code' => 'T10', 'role' => 'case_officer', 'needs_reason' => false, 'needs_office' => false, 'needs_step_up' => false],
        ]);

    expect(fn () => $list->handle($this->officer, '00000000-0000-4000-8000-000000000464'))->toThrow(CaseNotFound::class);
});

it('offers each simple change only when the list has it', function () {
    $this->actingAs($this->triage);
    Livewire::test(CasePage::class, ['case' => $this->registered])
        ->assertActionVisible('start_triage')
        ->assertActionHidden('accept_case')
        ->assertActionHidden('cancel_request')
        ->assertActionHidden('resume_case');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->registered])
        ->assertActionHidden('start_triage');
    Livewire::test(CasePage::class, ['case' => $this->assigned])
        ->assertActionVisible('accept_case')
        ->assertActionHidden('start_triage')
        ->assertActionHidden('resume_case');
    Livewire::test(CasePage::class, ['case' => $this->onHold])
        ->assertActionVisible('resume_case')
        ->assertActionHidden('accept_case');

    expect(array_keys(CasePage::simpleTransitions()))->toBe(['start_triage', 'accept_case', 'cancel_request', 'resume_case']);

    $page = Livewire::test(CasePage::class, ['case' => $this->onHold]);
    foreach (array_keys(CasePage::simpleTransitions()) as $name) {
        $page->assertActionExists($name, fn (Action $action): bool => $action->isConfirmationRequired());
    }
});

it('starts triage, and shows the new state at once', function () {
    $this->actingAs($this->triage);

    Livewire::test(CasePage::class, ['case' => $this->registered])
        ->assertSeeInOrder(['Where the case is', 'Registered'])
        ->callAction('start_triage')
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Triage'])
        ->assertActionHidden('start_triage');

    expect(ctrAsOwner(fn () => [
        DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->registered]),
        DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'case.state_changed' AND case_id = ? AND actor_ref = ? AND actor_role = 'triage_officer'", [$this->registered, $this->triage->id]),
    ]))->toEqual(['triage', 1]);
});

it('lets an officer of the office accept the case', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->assigned])
        ->callAction('accept_case')
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Investigation'])
        ->assertActionHidden('accept_case');

    expect(ctrAsOwner(fn () => [
        DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->assigned]),
        DB::scalar('SELECT officer_id FROM cases.assignments WHERE case_id = ? AND ended_at IS NULL', [$this->assigned]),
    ]))->toEqual(['investigation', $this->officer->id]);
});

it('resumes a case on hold', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->onHold])
        ->assertSeeInOrder(['Where the case is', 'On hold'])
        ->callAction('resume_case')
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Investigation']);

    expect(ctrAsOwner(fn () => DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->onHold])))->toBe('investigation');
});

it('cancels an information request', function () {
    $waiting = ctrAsOwner(fn () => ctrCase('GMS-2019-464004', 'awaiting_citizen', $this->office, $this->officer));
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $waiting])
        ->assertActionVisible('cancel_request')
        ->callAction('cancel_request')
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Investigation'])
        ->assertActionHidden('cancel_request');

    expect(ctrAsOwner(fn () => DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$waiting])))->toBe('investigation');
});
