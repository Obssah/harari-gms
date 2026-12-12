<?php

use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part z: a case's sensitivity (issue #508; C06; issue
| #222; Q79). Triage, the officer and their seniors raise it; a
| supervisor or above lowers it, or moves it sideways, with a step-up.
| Fixtures by the test superuser; the site itself as gms_staff, so RLS
| and the cases.* rules apply. Synthetic staff, offices, cases and texts
| only.
*/

const CSN_RAISE = 'Synthetic: the filing names a minor and a teacher.';
const CSN_LOWER = 'Synthetic: the second review found nothing sensitive.';

/** A staff member who can sign in, with one role in force in $office. */
function csnStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-csn';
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
function csnCode(StaffUser $who): string
{
    return (new Google2FA)->getCurrentOtp((string) $who->getAppAuthenticationSecret());
}

/** @return array{string, int} the case's sensitivity and how many changes it has, as stored */
function csnStored(string $case): array
{
    DB::statement('RESET ROLE');
    try {
        return [
            (string) DB::scalar('SELECT sensitivity FROM cases.cases WHERE id = ?', [$case]),
            (int) DB::scalar('SELECT count(*) FROM cases.sensitivity_changes WHERE case_id = ?', [$case]),
        ];
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Csn');
    $this->approver = $this->staff('Approver Csn');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CSN-A', 'Synthetic Office Csn A') RETURNING id");
    $this->officer = csnStaff('officer.csn@gms.invalid', 'case_officer', $this->officeA);
    $this->supervisor = csnStaff('supervisor.csn@gms.invalid', 'supervisor', $this->officeA);
    $this->appellate = csnStaff('appellate.csn@gms.invalid', 'appellate_officer', $this->officeA);

    $this->normal = $this->case('GMS-2019-508001', $this->officeA);
    $this->sensitive = $this->case('GMS-2019-508002', $this->officeA, 'sensitive');
    $this->seaSh = $this->case('GMS-2019-508003', $this->officeA, 'sea_sh');
    DB::statement('SET ROLE gms_staff');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets the officer raise the sensitivity to a level above, with a reason, and lists the change', function () {
    $this->actingAs($this->officer);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->normal])
        ->callAction('raise_sensitivity', data: [...['sensitivity' => 'sensitive', 'reason' => CSN_RAISE], ...$data]);

    Livewire::test(CasePage::class, ['case' => $this->normal])
        ->assertSeeInOrder(['Sensitivity changes', 'No change of sensitivity is recorded on this case.', 'Conflict declarations'])
        ->assertActionVisible('raise_sensitivity')
        ->assertActionHidden('lower_sensitivity')
        ->assertActionExists('raise_sensitivity', fn (Action $a): bool => $a->getModalDescription() === 'Fewer people see the case from now on. A case about a senior official goes to the independent queue at once.');
    $try(['sensitivity' => 'normal'])->assertHasActionErrors(['sensitivity' => 'in']);
    $try(['sensitivity' => 'secret'])->assertHasActionErrors(['sensitivity' => 'in']);
    $try(['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => 'Too short'])->assertHasActionErrors(['reason' => 'min']);
    $try(['reason' => str_repeat('x', 2001)])->assertHasActionErrors(['reason' => 'max']);
    expect(csnStored($this->normal))->toBe(['normal', 0]);

    $try([])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Sensitivity changes', 'From Normal to Sensitive', 'Staff officer.csn@gms.invalid, as Case officer, ', CSN_RAISE, 'Conflict declarations'])
        ->assertDontSee('No change of sensitivity is recorded on this case.');
    expect(csnStored($this->normal))->toBe(['sensitive', 1]);

    Livewire::test(CasePage::class, ['case' => $this->normal])
        ->callAction('raise_sensitivity', data: ['sensitivity' => 'sensitive', 'reason' => CSN_RAISE])
        ->assertHasActionErrors(['sensitivity' => 'in']);
    Livewire::test(CasePage::class, ['case' => $this->normal])
        ->callAction('raise_sensitivity', data: ['sensitivity' => 'sea_sh', 'reason' => CSN_RAISE])
        ->assertHasNoActionErrors()
        ->assertSee('From Sensitive to Sexual exploitation, abuse or harassment')
        ->assertActionHidden('raise_sensitivity')
        ->assertActionHidden('lower_sensitivity');
});

it('sends the officer back to My work when the case goes to the independent queue', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->normal])
        ->callAction('raise_sensitivity', data: ['sensitivity' => 'senior_official', 'reason' => CSN_RAISE])
        ->assertHasNoActionErrors()
        ->assertRedirect(MyWorkPage::getUrl());

    expect(csnStored($this->normal))->toBe(['senior_official', 1]);
});

it('lets a supervisor lower the sensitivity with a reason and an authenticator code', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->sensitive])->assertActionHidden('lower_sensitivity');
    $this->actingAs($this->appellate);
    Livewire::test(CasePage::class, ['case' => $this->sensitive])
        ->assertActionHidden('raise_sensitivity')->assertActionHidden('lower_sensitivity');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->normal])->assertActionHidden('lower_sensitivity');
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->sensitive])
        ->callAction('lower_sensitivity', data: [...['sensitivity' => 'normal', 'reason' => CSN_LOWER], ...$data]);
    Livewire::test(CasePage::class, ['case' => $this->sensitive])
        ->assertActionVisible('lower_sensitivity')
        ->assertActionExists('lower_sensitivity', fn (Action $a): bool => $a->getModalDescription() === 'More people may see the case from now on, so this needs a supervisor and an authenticator code. It also moves a case between sexual exploitation, abuse or harassment and a senior official.');
    $try(['sensitivity' => 'sensitive', 'step_up_code' => '123456'])->assertHasActionErrors(['sensitivity' => 'in']);
    $try(['sensitivity' => 'sea_sh', 'step_up_code' => '123456'])->assertHasActionErrors(['sensitivity' => 'in']);
    $try(['reason' => 'Too short', 'step_up_code' => '123456'])->assertHasActionErrors(['reason' => 'min']);
    $try(['reason' => str_repeat('x', 2001), 'step_up_code' => '123456'])->assertHasActionErrors(['reason' => 'max']);
    $try(['step_up_code' => ''])->assertHasActionErrors(['step_up_code' => 'required']);
    $code = csnCode($this->supervisor);
    $try(['step_up_code' => $code === '000000' ? '111111' : '000000'])
        ->assertNotified('That code is not right. Try the newest code.')
        ->assertActionMounted('lower_sensitivity');
    expect(csnStored($this->sensitive))->toBe(['sensitive', 0]);

    $try(['step_up_code' => $code])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['From Sensitive to Normal', 'Staff supervisor.csn@gms.invalid, as Supervisor, ', CSN_LOWER])
        ->assertActionHidden('lower_sensitivity')
        ->assertActionVisible('raise_sensitivity');
    expect(csnStored($this->sensitive))->toBe(['normal', 1]);
});

it('offers a supervisor the levels below and the one beside, and a move to a senior official hides the case', function () {
    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->seaSh])
        ->assertActionHidden('raise_sensitivity')
        ->assertActionVisible('lower_sensitivity');
    Livewire::test(CasePage::class, ['case' => $this->seaSh])
        ->callAction('lower_sensitivity', data: ['sensitivity' => 'sea_sh', 'reason' => CSN_LOWER, 'step_up_code' => '123456'])
        ->assertHasActionErrors(['sensitivity' => 'in']);
    Livewire::test(CasePage::class, ['case' => $this->seaSh])
        ->callAction('lower_sensitivity', data: ['sensitivity' => 'senior_official', 'reason' => CSN_LOWER, 'step_up_code' => csnCode($this->supervisor)])
        ->assertHasNoActionErrors()
        ->assertRedirect(MyWorkPage::getUrl());

    expect(csnStored($this->seaSh))->toBe(['senior_official', 1]);
});
