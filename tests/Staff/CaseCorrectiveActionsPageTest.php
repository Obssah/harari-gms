<?php

use App\Actions\Cases\CorrectiveActions;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page: the case's corrective actions, and linking one
| (issue #520; C16; Q115). Fixtures by the test superuser; the site
| itself as gms_staff, so RLS and cases.link_corrective_action_case
| apply. Synthetic staff, offices, cases and root causes only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cclStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-ccl';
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

/** A case under investigation in $office, accepted by $officer, with root cause $code (none for null). */
function cclCase(string $reference, string $office, StaffUser $officer, ?string $code): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$id, $office, $officer->id]);
    if ($code !== null) {
        DB::insert("INSERT INTO cases.root_cause_tags (case_id, code, tagged_by, tagged_role) VALUES (?, ?, ?, 'case_officer')", [$id, $code, $officer->id]);
    }

    return $id;
}

/** The date $days from today in Addis Ababa. */
function cclDay(int $days): string
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->addDays($days)->toDateString();
}

/** @return array<string, string> action id => when the case was linked to it, as stored */
function cclLinkedAt(string $case): array
{
    DB::statement('RESET ROLE');
    try {
        return array_column(array_map(fn (object $row): array => (array) $row, DB::select(
            'SELECT action_id, linked_at FROM cases.corrective_action_cases WHERE case_id = ?',
            [$case],
        )), 'linked_at', 'action_id');
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ccl');
    $this->approver = $this->staff('Approver Ccl');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CCL-A', 'Synthetic Office Ccl') RETURNING id");
    $this->officer = cclStaff('officer.ccl@gms.invalid', 'case_officer', $this->office);
    $this->colleague = cclStaff('colleague.ccl@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = cclStaff('supervisor.ccl@gms.invalid', 'supervisor', $this->office);
    $this->appellate = cclStaff('appellate.ccl@gms.invalid', 'appellate_officer', $this->office);
    DB::insert("INSERT INTO config.root_causes (code, kind, label) VALUES
        ('ccl_late', 'service', 'Synthetic: a late service'),
        ('ccl_rule', 'regulation', 'Synthetic: an unclear rule')");

    $this->case = cclCase('GMS-2019-520001', $this->office, $this->officer, 'ccl_late');
    $this->untagged = cclCase('GMS-2019-520002', $this->office, $this->officer, null);

    $actions = app(CorrectiveActions::class);
    $open = fn (string $code, string $title, StaffUser $owner): string => $actions->open($this->supervisor, $this->office, $code, $title, 'Synthetic: what the office will do about it.', $owner->id, cclDay(30));
    $this->owned = $open('ccl_late', 'Synthetic: post the hours', $this->officer);
    $this->managed = $open('ccl_late', 'Synthetic: train the desk', $this->supervisor);
    $this->colleagues = $open('ccl_late', 'Synthetic: fix the queue', $this->colleague);
    $open('ccl_rule', 'Synthetic: rewrite the rule', $this->officer);
    $closed = $open('ccl_late', 'Synthetic: fix the sign', $this->officer);
    $actions->close($this->supervisor, $closed, 'done', 'Synthetic: the sign is fixed.');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers the open actions for the case\'s root cause that the person owns or manages', function () {
    $linkable = fn (CasePage $page): array => (fn (): array => $this->linkableCorrectiveActions())->call($page);

    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Root cause', 'Corrective actions', 'The case is not linked to a corrective action you can see.', 'Hold requests'])
        ->assertActionVisible('link_corrective_action')
        ->assertActionExists('link_corrective_action', fn (Action $a): bool => $a->getModalDescription() === 'The open corrective actions for the case\'s root cause, at an office you manage or that you own. A link stays: it cannot be removed.');
    expect($linkable($page->instance()))->toBe([$this->owned => 'Synthetic: post the hours (Synthetic Office Ccl)']);
    Livewire::test(CasePage::class, ['case' => $this->untagged])->assertActionHidden('link_corrective_action');

    $this->actingAs($this->supervisor);
    expect($linkable(Livewire::test(CasePage::class, ['case' => $this->case])->instance()))->toBe([
        $this->colleagues => 'Synthetic: fix the queue (Synthetic Office Ccl)',
        $this->owned => 'Synthetic: post the hours (Synthetic Office Ccl)',
        $this->managed => 'Synthetic: train the desk (Synthetic Office Ccl)',
    ]);
    Livewire::test(CasePage::class, ['case' => $this->untagged])->assertActionHidden('link_corrective_action');

    $this->actingAs($this->appellate);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('link_corrective_action');
});

it('links the case, lists the link, and no longer offers that action', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('link_corrective_action', data: ['corrective_action' => $this->managed])
        ->assertHasActionErrors(['corrective_action' => 'in']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('link_corrective_action', data: ['corrective_action' => ''])
        ->assertHasActionErrors(['corrective_action' => 'required']);
    expect(cclLinkedAt($this->case))->toBe([]);

    $after = Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('link_corrective_action', data: ['corrective_action' => $this->owned])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Corrective actions', 'Synthetic: post the hours', 'Synthetic Office Ccl', 'Open', 'Linked by Staff officer.ccl@gms.invalid, ', 'Hold requests']);
    expect((fn (): array => $this->linkableCorrectiveActions())->call($after->instance()))->toBe([]);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('link_corrective_action');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('link_corrective_action', data: ['corrective_action' => $this->managed])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved');

    DB::statement('RESET ROLE');
    DB::update('UPDATE cases.corrective_actions SET due_on = ?::date WHERE id = ?', [cclDay(-2), $this->owned]);
    DB::statement('SET ROLE gms_staff');
    $at = cclLinkedAt($this->case);
    $this->actingAs($this->appellate);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder([
            'Corrective actions',
            'Synthetic: train the desk', 'Open', 'Linked by Staff supervisor.ccl@gms.invalid, '.MyWorkPage::time($at[$this->managed]),
            'Synthetic: post the hours', 'Overdue', 'Linked by Staff officer.ccl@gms.invalid, '.MyWorkPage::time($at[$this->owned]),
            'Hold requests',
        ]);
    expect(array_column($page->instance()->correctiveActions(), 'office'))->toBe(['Synthetic Office Ccl', 'Synthetic Office Ccl']);
    expect(app(CorrectiveActions::class)->forCase($this->supervisor, 'not-a-uuid'))->toBe([])
        ->and(array_column(app(CorrectiveActions::class)->forCase($this->supervisor, $this->case), 'id'))->toBe([$this->managed, $this->owned]);
});
