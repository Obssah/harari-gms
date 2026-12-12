<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part s: add a task, a hearing or a field visit, for a
| colleague picked from cases.task_assignees (issue #494; C05e; Q128).
| Fixtures by the test superuser; the site itself as gms_staff, so RLS and
| the cases.*_case_task rules apply. Synthetic staff, offices, cases and
| texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cpaStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cpa';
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
function cpaDay(int $days): string
{
    return now('Africa/Addis_Ababa')->addDays($days)->format('Y-m-d');
}

/** @return list<array<string, mixed>> the tasks on the case as stored, oldest first */
function cpaStored(): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            "SELECT kind, title, assignee_staff_id::text AS assignee, due_on::text AS due_on,
                    to_char(starts_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS starts, place, created_by::text AS created_by
             FROM cases.tasks WHERE case_id = ? ORDER BY created_at, id",
            [test()->case],
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cpa');
    $this->approver = $this->staff('Approver Cpa');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CPA-A', 'Synthetic Office Cpa') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CPA-B', 'Synthetic Office Cpa B') RETURNING id");
    $this->officer = cpaStaff('officer.cpa@gms.invalid', 'case_officer', $this->office);
    $this->colleague = cpaStaff('colleague.cpa@gms.invalid', 'case_officer', $this->office);
    $this->triage = cpaStaff('triage.cpa@gms.invalid', 'triage_officer', $this->office);
    $this->elsewhere = cpaStaff('elsewhere.cpa@gms.invalid', 'case_officer', $this->otherOffice);

    $this->case = $this->case('GMS-2019-494001', $this->office);
    $this->registered = $this->case('GMS-2019-494002', $this->office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers to add a task only to staff who handle cases, while the case is being worked on', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionVisible('add_task')
        ->assertActionExists('add_task', fn ($action): bool => $action->getModalDescription()
            === 'For a colleague who handles cases and sees this case, due today or later. A hearing has a start time and a place; a field visit has a place.');
    Livewire::test(CasePage::class, ['case' => $this->registered])->assertActionHidden('add_task');

    $this->actingAs($this->triage);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('add_task');
});

it('adds a task for a colleague who sees the case, and shows it at once', function () {
    $this->actingAs($this->officer);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction('add_task', data: [
        ...['kind' => 'task', 'title' => 'Synthetic: ask the kebele for the register', 'assignee' => $this->colleague->id, 'due' => cpaDay(2)],
        ...$data,
    ]);

    $try(['kind' => ''])->assertHasActionErrors(['kind' => 'required']);
    $try(['kind' => 'meeting'])->assertHasActionErrors(['kind' => 'in']);
    $try(['title' => ''])->assertHasActionErrors(['title' => 'required']);
    $try(['title' => 'ab'])->assertHasActionErrors(['title' => 'min']);
    $try(['title' => str_repeat('a', 201)])->assertHasActionErrors(['title' => 'max']);
    $try(['assignee' => ''])->assertHasActionErrors(['assignee' => 'required']);
    foreach ([$this->elsewhere, $this->triage] as $who) {
        $try(['assignee' => $who->id])->assertHasActionErrors(['assignee' => 'in']);
    }
    $try(['due' => ''])->assertHasActionErrors(['due' => 'required']);
    $try(['due' => cpaDay(-1)])->assertHasActionErrors(['due' => 'after_or_equal']);
    expect(cpaStored())->toBe([]);

    $try(['place' => 'Synthetic: not asked for', 'starts' => cpaDay(2).' 09:00'])->assertHasNoActionErrors()->assertNotified('Saved')
        ->assertSeeInOrder(['Tasks, hearings and field visits', 'Task: Synthetic: ask the kebele for the register',
            'For Staff colleague.cpa@gms.invalid, due '.cpaDay(2), 'Open', 'Internal notes']);
    expect(cpaStored())->toBe([['kind' => 'task', 'title' => 'Synthetic: ask the kebele for the register', 'assignee' => $this->colleague->id,
        'due_on' => cpaDay(2), 'starts' => null, 'place' => null, 'created_by' => $this->officer->id]]);

    // The officer is among the colleagues, and today is soon enough.
    $try(['assignee' => $this->officer->id, 'due' => cpaDay(0)])->assertNotified('Saved');
    expect(array_column(cpaStored(), 'assignee'))->toBe([$this->colleague->id, $this->officer->id]);
});

it('adds a hearing at a time and place, due on its day', function () {
    $this->actingAs($this->officer);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction('add_task', data: [
        ...['kind' => 'hearing', 'title' => 'Synthetic: hear both sides', 'assignee' => $this->colleague->id,
            'starts' => cpaDay(4).' 09:30', 'place' => 'Synthetic meeting room 2'],
        ...$data,
    ]);

    $try(['starts' => ''])->assertHasActionErrors(['starts' => 'required']);
    $try(['place' => ''])->assertHasActionErrors(['place' => 'required']);
    $try(['place' => 'ab'])->assertHasActionErrors(['place' => 'min']);
    $try(['place' => str_repeat('a', 201)])->assertHasActionErrors(['place' => 'max']);
    $try(['starts' => cpaDay(-1).' 09:30'])->assertHasNoActionErrors()
        ->assertNotified(Notification::make()->danger()->title('Not changed')->body('A task is due today or later; a hearing is due on the day it starts.'))
        ->assertActionMounted('add_task');
    expect(cpaStored())->toBe([]);

    $try(['due' => cpaDay(9)])->assertHasNoActionErrors()->assertNotified('Saved')
        ->assertSee('Hearing: Synthetic: hear both sides')
        ->assertSee('Starts '.cpaDay(4).' 09:30')
        ->assertSee('At Synthetic meeting room 2');
    expect(cpaStored())->toBe([['kind' => 'hearing', 'title' => 'Synthetic: hear both sides', 'assignee' => $this->colleague->id,
        'due_on' => cpaDay(4), 'starts' => cpaDay(4).' 09:30', 'place' => 'Synthetic meeting room 2', 'created_by' => $this->officer->id]]);
});

it('adds a field visit with a place, and no start time', function () {
    $this->actingAs($this->officer);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction('add_task', data: [
        ...['kind' => 'field_visit', 'title' => 'Synthetic: visit the water point', 'assignee' => $this->colleague->id,
            'due' => cpaDay(3), 'place' => 'Synthetic kebele 04', 'starts' => cpaDay(3).' 10:00'],
        ...$data,
    ]);

    $try(['place' => ''])->assertHasActionErrors(['place' => 'required']);
    $try(['due' => ''])->assertHasActionErrors(['due' => 'required']);
    $try([])->assertHasNoActionErrors()->assertNotified('Saved')->assertSee('Field visit: Synthetic: visit the water point');
    expect(cpaStored())->toBe([['kind' => 'field_visit', 'title' => 'Synthetic: visit the water point', 'assignee' => $this->colleague->id,
        'due_on' => cpaDay(3), 'starts' => null, 'place' => 'Synthetic kebele 04', 'created_by' => $this->officer->id]]);
});
