<?php

use App\Actions\Cases\CorrectiveActions;
use App\Filament\Pages\CorrectiveActionsPage;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C16 corrective actions page, part b: change the owner or due date
| of an open action, and close it (issue #518; Q115). Fixtures by the
| test superuser; the site itself as gms_staff, so RLS and the cases.*
| corrective action functions apply. Synthetic staff, offices and root
| causes only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cxmStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cxm';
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

/** The date $days from today in Addis Ababa. */
function cxmDay(int $days): string
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->addDays($days)->toDateString();
}

/** @return object{owner_id: string, due_on: string, status: string, outcome: ?string, closed_by: ?string} the action as stored */
function cxmStored(string $action): object
{
    DB::statement('RESET ROLE');
    try {
        /** @var object{owner_id: string, due_on: string, status: string, outcome: ?string, closed_by: ?string} */
        return DB::selectOne('SELECT owner_id, due_on::text AS due_on, status, outcome, closed_by FROM cases.corrective_actions WHERE id = ?', [$action]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<array{action: string, actor_ref: string, data: array<string, mixed>}> the audit events about the action after it was opened, oldest first */
function cxmEvents(string $action): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): array => [
            'action' => $row->action,
            'actor_ref' => $row->actor_ref,
            'data' => json_decode($row->data, true, 512, JSON_THROW_ON_ERROR),
        ], DB::select(
            "SELECT action, actor_ref, data FROM audit.events WHERE subject = ? AND action <> 'corrective_action.opened' ORDER BY id",
            ['cases.corrective_actions:'.$action],
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cxm');
    $this->approver = $this->staff('Approver Cxm');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CXM-A', 'Synthetic Office Cxm') RETURNING id");
    $this->other = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CXM-B', 'Synthetic Other Cxm') RETURNING id");
    $this->officer = cxmStaff('officer.cxm@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = cxmStaff('supervisor.cxm@gms.invalid', 'supervisor', $this->office);
    $this->head = cxmStaff('head.cxm@gms.invalid', 'office_head', $this->office);
    $this->elsewhere = cxmStaff('elsewhere.cxm@gms.invalid', 'case_officer', $this->other);
    DB::insert("INSERT INTO config.root_causes (code, kind, label) VALUES ('cxm_late', 'service', 'Synthetic: a late service')");

    $actions = app(CorrectiveActions::class);
    $this->action = $actions->open($this->supervisor, $this->office, 'cxm_late', 'Synthetic: post the hours', 'Synthetic: post the opening hours at the counter.', $this->officer->id, cxmDay(30));
    $this->closed = $actions->open($this->supervisor, $this->office, 'cxm_late', 'Synthetic: fix the sign', 'Synthetic: fix the sign at the gate.', $this->officer->id, cxmDay(20));
    $actions->close($this->supervisor, $this->closed, 'done', 'Synthetic: the sign is fixed.');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers changing and closing an open action to its office\'s managers only', function () {
    expect(CorrectiveActionsPage::closedAs())->toBe(['done' => 'Done', 'dropped' => 'Dropped']);

    $this->actingAs($this->officer);
    Livewire::test(CorrectiveActionsPage::class)
        ->assertTableActionHidden('change_action', $this->action)
        ->assertTableActionHidden('close_action', $this->action);

    foreach ([$this->supervisor, $this->head] as $manager) {
        $this->actingAs($manager);
        Livewire::test(CorrectiveActionsPage::class)
            ->assertTableActionVisible('change_action', $this->action)
            ->assertTableActionVisible('close_action', $this->action)
            ->assertTableActionHidden('change_action', $this->closed)
            ->assertTableActionHidden('close_action', $this->closed)
            ->assertTableActionExists('close_action', fn (Action $a): bool => $a->getModalDescription() === 'Closing is final. The action stays in the list with its outcome, and no case can be linked to it any more.', $this->action);
    }
});

it('gives an open action another owner or due date', function () {
    $this->actingAs($this->supervisor);
    $try = fn (array $data) => Livewire::test(CorrectiveActionsPage::class)->callTableAction('change_action', $this->action, $data);

    Livewire::test(CorrectiveActionsPage::class)
        ->mountTableAction('change_action', $this->action)
        ->assertTableActionDataSet(['owner' => $this->officer->id, 'due' => cxmDay(30)]);

    $try(['owner' => $this->elsewhere->id, 'due' => cxmDay(-1)])->assertHasTableActionErrors(['owner' => 'in', 'due']);
    $try(['owner' => '', 'due' => ''])->assertHasTableActionErrors(['owner' => 'required', 'due' => 'required']);
    $try(['owner' => $this->officer->id, 'due' => cxmDay(30)])->assertHasNoTableActionErrors()->assertNotified('Nothing changed');
    expect(cxmEvents($this->action))->toBe([]);

    $try(['owner' => $this->head->id, 'due' => cxmDay(30)])->assertHasNoTableActionErrors()->assertNotified('Saved');
    $stored = cxmStored($this->action);
    expect([$stored->owner_id, $stored->due_on])->toBe([$this->head->id, cxmDay(30)]);

    $this->actingAs($this->head);
    $try(['owner' => $this->head->id, 'due' => cxmDay(45)])->assertHasNoTableActionErrors()->assertNotified('Saved')
        ->assertSeeInOrder(['Synthetic: post the hours', 'Staff head.cxm@gms.invalid', cxmDay(45), 'Open']);
    $stored = cxmStored($this->action);
    expect([$stored->owner_id, $stored->due_on])->toBe([$this->head->id, cxmDay(45)])
        ->and(array_map(fn (array $e): array => [$e['action'], $e['actor_ref'], array_keys($e['data']['changes'])], cxmEvents($this->action)))
        ->toBe([
            ['corrective_action.changed', $this->supervisor->id, ['owner_id']],
            ['corrective_action.changed', $this->head->id, ['due_on']],
        ]);
});

it('closes an open action as done or dropped, with an outcome', function () {
    $this->actingAs($this->head);
    $try = fn (array $data) => Livewire::test(CorrectiveActionsPage::class)->callTableAction('close_action', $this->action, $data);

    $try(['closed_as' => 'open', 'outcome' => 'Too short'])->assertHasTableActionErrors(['closed_as' => 'in', 'outcome' => 'min']);
    $try(['closed_as' => '', 'outcome' => str_repeat('a', 2001)])->assertHasTableActionErrors(['closed_as' => 'required', 'outcome' => 'max']);
    $try(['closed_as' => 'done', 'outcome' => ''])->assertHasTableActionErrors(['outcome' => 'required']);
    expect(cxmStored($this->action)->status)->toBe('open');

    $try(['closed_as' => 'dropped', 'outcome' => "  Synthetic: the counter moved to another office.\n"])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Synthetic: post the hours', 'Staff officer.cxm@gms.invalid', cxmDay(30), 'Dropped']);
    $stored = cxmStored($this->action);
    expect([$stored->status, $stored->outcome, $stored->closed_by])->toBe(['dropped', 'Synthetic: the counter moved to another office.', $this->head->id]);

    Livewire::test(CorrectiveActionsPage::class)
        ->assertTableActionHidden('change_action', $this->action)
        ->assertTableActionHidden('close_action', $this->action);
});
