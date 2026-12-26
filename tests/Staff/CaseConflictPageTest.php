<?php

use App\Actions\Cases\ClearConflict;
use App\Actions\Cases\DeclareConflict;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part y: the conflict declarations on a case (issue
| #506; C11; issue #218; Q77). Anyone who sees the case declares one and
| loses sight of it at once; a supervisor clears one with a reason and a
| step-up. Fixtures by the test superuser; the site itself as gms_staff,
| so RLS and the cases.* rules apply. Synthetic staff, offices, cases and
| texts only.
*/

const CCF_REASON = 'Synthetic: the complainant is my cousin.';
const CCF_CLEARED = 'Synthetic: the cousin moved away and the link is gone.';

/** A staff member who can sign in, with one role in force in $office. */
function ccfStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-ccf';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$user->id, $role, 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** $who's current authenticator code. */
function ccfCode(StaffUser $who): string
{
    return (new Google2FA)->getCurrentOtp((string) $who->getAppAuthenticationSecret());
}

/** @return list<array<string, mixed>> the declarations on $case as stored, oldest first */
function ccfStored(string $case): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            'SELECT staff_id::text AS staff, reason, cleared_by::text AS cleared_by, clear_reason FROM cases.conflict_declarations WHERE case_id = ? ORDER BY declared_at, id',
            [$case],
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ccf');
    $this->approver = $this->staff('Approver Ccf');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CCF-A', 'Synthetic Office Ccf A') RETURNING id");
    $this->officer = ccfStaff('officer.ccf@gms.invalid', 'case_officer', $this->officeA);
    $this->officer2 = ccfStaff('officer2.ccf@gms.invalid', 'case_officer', $this->officeA);
    $this->supervisor = ccfStaff('supervisor.ccf@gms.invalid', 'supervisor', $this->officeA);

    $this->case = $this->case('GMS-2019-506001', $this->officeA);
    $this->plainCase = $this->case('GMS-2019-506002', $this->officeA);
    DB::statement('SET ROLE gms_staff');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets anyone who sees the case declare a conflict, and then hides the case from them', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Appeal', 'Conflict declarations', 'Only a supervisor sees the declarations on a case.', 'Audit trail'])
        ->assertActionVisible('declare_conflict')
        ->assertActionHidden('clear_conflict')
        ->assertActionExists('declare_conflict', fn (Action $a): bool => $a->getModalDescription() === 'The case is hidden from you at once, and stays hidden until a supervisor clears your declaration. A supervisor reads your reason; the citizen never does.')
        ->callAction('declare_conflict', data: ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('declare_conflict', data: ['reason' => str_repeat('x', 1001)])
        ->assertHasActionErrors(['reason' => 'max']);
    expect(ccfStored($this->case))->toBe([]);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('declare_conflict', data: ['reason' => CCF_REASON])
        ->assertHasNoActionErrors()
        ->assertRedirect(MyWorkPage::getUrl());

    expect(ccfStored($this->case))->toBe([['staff' => $this->officer->id, 'reason' => CCF_REASON, 'cleared_by' => null, 'clear_reason' => null]]);
    StaffSession::start(session()->driver());
    $this->actingAs($this->officer)->get('/cases/'.$this->case)->assertNotFound()->assertDontSee(CCF_REASON);
});

it('shows a supervisor the declarations, and lets them clear an open one with a reason and a step-up', function () {
    $id = (new DeclareConflict)->handle($this->officer, $this->case, CCF_REASON);

    $this->actingAs($this->officer2);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('Only a supervisor sees the declarations on a case.')
        ->assertDontSee(CCF_REASON)
        ->assertActionHidden('clear_conflict');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->plainCase])
        ->assertSeeInOrder(['Conflict declarations', 'No one has declared a conflict of interest on this case.', 'Audit trail'])
        ->assertActionHidden('clear_conflict');
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Conflict declarations', 'Declared by Staff officer.ccf@gms.invalid, ', CCF_REASON, 'Open: the case is hidden from them', 'Audit trail']);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('clear_conflict', data: [...['declaration' => $id, 'reason' => CCF_CLEARED], ...$data]);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('clear_conflict')
        ->assertActionExists('clear_conflict', fn (Action $a): bool => $a->getModalDescription() === 'The person who declared sees the case again. The declaration, and why it was cleared, are kept.');
    $try(['declaration' => '00000000-0000-7000-8000-000000506999', 'step_up_code' => '123456'])->assertHasActionErrors(['declaration' => 'in']);
    $try(['reason' => '', 'step_up_code' => '123456'])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => str_repeat('x', 1001), 'step_up_code' => '123456'])->assertHasActionErrors(['reason' => 'max']);
    $try(['step_up_code' => ''])->assertHasActionErrors(['step_up_code' => 'required']);
    $code = ccfCode($this->supervisor);
    $try(['step_up_code' => $code === '000000' ? '111111' : '000000'])
        ->assertNotified('That code is not right. Try the newest code.')
        ->assertActionMounted('clear_conflict');
    expect(ccfStored($this->case)[0]['cleared_by'])->toBeNull();

    $try(['step_up_code' => $code])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Declared by Staff officer.ccf@gms.invalid, ', 'Cleared by Staff supervisor.ccf@gms.invalid, ', 'Why it was cleared: '.CCF_CLEARED])
        ->assertDontSee('Open: the case is hidden from them')
        ->assertActionHidden('clear_conflict');

    expect(ccfStored($this->case))->toBe([['staff' => $this->officer->id, 'reason' => CCF_REASON, 'cleared_by' => $this->supervisor->id, 'clear_reason' => CCF_CLEARED]]);
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertSee('GMS-2019-506001');
});

it('lists every declaration, and offers only the open ones to clear', function () {
    $first = (new DeclareConflict)->handle($this->officer, $this->case, CCF_REASON);
    $second = (new DeclareConflict)->handle($this->officer2, $this->case, 'Synthetic: I worked for the office named.');
    $this->stepUp($this->supervisor->id, ClearConflict::STEP_UP_ACTION, $this->case);
    (new ClearConflict)->handle($this->supervisor, $first, CCF_CLEARED);

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee(['Declared by Staff officer.ccf@gms.invalid, ', 'Declared by Staff officer2.ccf@gms.invalid, ', 'Synthetic: I worked for the office named.', 'Open: the case is hidden from them', 'Why it was cleared: '.CCF_CLEARED])
        ->callAction('clear_conflict', data: ['declaration' => $first, 'reason' => CCF_CLEARED, 'step_up_code' => '123456'])
        ->assertHasActionErrors(['declaration' => 'in']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('clear_conflict', data: ['declaration' => $second, 'reason' => CCF_CLEARED, 'step_up_code' => ccfCode($this->supervisor)])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved');

    expect(array_column(ccfStored($this->case), 'cleared_by'))->toBe([$this->supervisor->id, $this->supervisor->id]);
});

it('fills the reason from a quick pick, and keeps words of the person\'s own (screen C11)', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionExists('declare_conflict', fn (Action $a): bool => $a->getModalSubmitActionLabel() === 'Declare and step aside')
        ->mountAction('declare_conflict')
        ->fillForm(['preset' => 'knows_party'])
        ->assertActionDataSet(['reason' => 'I know the complainant or a person named in the case.'])
        ->fillForm(['preset' => 'relationship'])
        ->assertActionDataSet(['reason' => 'I have a family or financial relationship with someone in the case.'])
        ->fillForm(['preset' => 'other'])
        ->assertActionDataSet(['reason' => 'I have a family or financial relationship with someone in the case.'])
        ->fillForm(['reason' => 'Synthetic: my own words.', 'preset' => 'office_named'])
        ->assertActionDataSet(['reason' => 'Synthetic: my own words.']);
});
