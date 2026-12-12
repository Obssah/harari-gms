<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part r: tasks, hearings and field visits (issue #492;
| C05e), over CaseTasks (#335, Q128). Fixtures by the test superuser; the
| site itself as gms_staff, so RLS and the cases.*_case_task rules apply.
| Synthetic staff, offices, cases and texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cptStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cpt';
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

/** The Addis Ababa day $days from today, Y-m-d. */
function cptDay(int $days): string
{
    return now('Africa/Addis_Ababa')->addDays($days)->format('Y-m-d');
}

/**
 * A task on the case, written by the test superuser.
 *
 * @param  array<string, mixed>  $columns
 */
function cptTask(string $kind, string $title, StaffUser $assignee, StaffUser $by, string $due, array $columns = []): string
{
    return (string) DB::table('cases.tasks')->insertGetId([
        'case_id' => test()->case, 'kind' => $kind, 'title' => $title, 'assignee_staff_id' => $assignee->id,
        'due_on' => $due, 'created_by' => $by->id, 'created_role' => 'supervisor', ...$columns,
    ]);
}

/** @return array{status: string, outcome: ?string, closed_by: ?string} the task as stored */
function cptStored(string $task): array
{
    DB::statement('RESET ROLE');
    try {
        return (array) DB::selectOne('SELECT status, outcome, closed_by::text AS closed_by FROM cases.tasks WHERE id = ?', [$task]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cpt');
    $this->approver = $this->staff('Approver Cpt');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CPT-A', 'Synthetic Office Cpt') RETURNING id");
    $this->officer = cptStaff('officer.cpt@gms.invalid', 'case_officer', $this->office);
    $this->colleague = cptStaff('colleague.cpt@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = cptStaff('supervisor.cpt@gms.invalid', 'supervisor', $this->office);

    $this->case = $this->case('GMS-2019-492001', $this->office);
    $this->empty = $this->case('GMS-2019-492002', $this->office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id IN (?, ?)", [$this->case, $this->empty]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    $this->task = cptTask('task', 'Synthetic: call the woreda office', $this->officer, $this->supervisor, cptDay(3));
    $this->hearing = cptTask('hearing', 'Synthetic: hear both sides', $this->colleague, $this->supervisor, cptDay(5), [
        'starts_at' => now('Africa/Addis_Ababa')->addDays(5)->setTime(9, 30)->toIso8601String(), 'place' => 'Synthetic meeting room 2',
    ]);
    $this->late = cptTask('task', 'Synthetic: collect the receipts', $this->officer, $this->officer, cptDay(-2));
    $this->visit = cptTask('field_visit', 'Synthetic: visit the water point', $this->colleague, $this->supervisor, cptDay(-5), [
        'place' => 'Synthetic kebele 04', 'status' => 'done', 'outcome' => 'Synthetic: the pump was broken.',
        'closed_by' => $this->colleague->id, 'closed_role' => 'case_officer', 'closed_at' => now()->subDays(3),
    ]);
    $this->minutes = cptTask('task', 'Synthetic: ask for the minutes', $this->officer, $this->supervisor, cptDay(-4), [
        'status' => 'cancelled', 'outcome' => 'Synthetic: the minutes came by post.',
        'closed_by' => $this->supervisor->id, 'closed_role' => 'supervisor', 'closed_at' => now()->subDay(),
    ]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lists open tasks first, soonest due, then closed ones, most recent first', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder([
            'Tasks, hearings and field visits',
            'Task: Synthetic: collect the receipts', 'For Staff officer.cpt@gms.invalid, due '.cptDay(-2).' · Open, overdue',
            'Task: Synthetic: call the woreda office', 'due '.cptDay(3).' · Open',
            'Hearing: Synthetic: hear both sides', 'For Staff colleague.cpt@gms.invalid, due '.cptDay(5).' · Open',
            'Starts '.now('Africa/Addis_Ababa')->addDays(5)->format('Y-m-d').' 09:30', 'At Synthetic meeting room 2',
            'Task: Synthetic: ask for the minutes', 'Cancelled', 'Why it was cancelled: Synthetic: the minutes came by post.', 'Closed',
            'Field visit: Synthetic: visit the water point', 'Done', 'At Synthetic kebele 04', 'What came of it: Synthetic: the pump was broken.', 'Closed',
            'Internal notes',
        ])
        ->assertActionVisible('complete_task')
        ->assertActionVisible('cancel_task');

    Livewire::test(CasePage::class, ['case' => $this->empty])
        ->assertSeeInOrder(['Tasks, hearings and field visits', 'No task yet.', 'Internal notes'])
        ->assertActionHidden('complete_task')
        ->assertActionHidden('cancel_task');
});

it('lets the assignee mark a task done, and says why not otherwise', function () {
    $this->actingAs($this->officer);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('complete_task', data: [...['task' => $this->task, 'outcome' => ''], ...$data]);

    $try(['task' => ''])->assertHasActionErrors(['task' => 'required']);
    $try(['task' => $this->visit, 'outcome' => 'Synthetic: again.'])->assertHasActionErrors(['task' => 'in']);
    $try(['task' => $this->minutes])->assertHasActionErrors(['task' => 'in']);
    $try(['outcome' => 'ab'])->assertHasActionErrors(['outcome' => 'min']);
    $try(['outcome' => str_repeat('a', 2001)])->assertHasActionErrors(['outcome' => 'max']);
    $try(['task' => $this->hearing, 'outcome' => 'Synthetic: both sides came.'])
        ->assertNotified(Notification::make()->danger()->title('Not changed')->body('The assignee, a supervisor or an office head completes a task.'))
        ->assertActionMounted('complete_task');

    $try([])->assertHasNoActionErrors()->assertNotified('Saved')
        ->assertSee('Task: Synthetic: call the woreda office')
        ->assertDontSee('due '.cptDay(3).' · Open');
    expect(cptStored($this->task))->toBe(['status' => 'done', 'outcome' => null, 'closed_by' => $this->officer->id]);

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('complete_task', data: ['task' => $this->hearing, 'outcome' => ''])
        ->assertNotified(Notification::make()->danger()->title('Not changed')->body('A hearing or a field visit says what came of it, in 3 to 2000 characters.'));
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('complete_task', data: ['task' => $this->hearing, 'outcome' => 'Synthetic: both sides came.'])
        ->assertNotified('Saved')
        ->assertSee('What came of it: Synthetic: both sides came.');
    expect(cptStored($this->hearing))->toBe(['status' => 'done', 'outcome' => 'Synthetic: both sides came.', 'closed_by' => $this->supervisor->id]);
});

it('lets whoever added a task cancel it with a reason, and says why not otherwise', function () {
    $this->actingAs($this->colleague);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('cancel_task', data: [...['task' => $this->late, 'reason' => 'Synthetic: not needed now.'], ...$data]);

    $try(['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => 'ab'])->assertHasActionErrors(['reason' => 'min']);
    $try(['reason' => str_repeat('a', 2001)])->assertHasActionErrors(['reason' => 'max']);
    $try([])->assertNotified(Notification::make()->danger()->title('Not changed')->body('Whoever added the task, a supervisor or an office head cancels it.'));
    expect(cptStored($this->late)['status'])->toBe('open');

    $this->actingAs($this->officer);
    $try([])->assertHasNoActionErrors()->assertNotified('Saved')
        ->assertSee('Why it was cancelled: Synthetic: not needed now.');
    expect(cptStored($this->late))->toBe(['status' => 'cancelled', 'outcome' => 'Synthetic: not needed now.', 'closed_by' => $this->officer->id]);
});
