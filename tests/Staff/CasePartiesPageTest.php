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
| The C05 case page, part aa: who the case is about (issue #510; issue
| #226; Q35; Q81). Triage, the officer and their seniors name an office
| with its official, or an unknown official; a supervisor or above
| removes one named in error, with a step-up. Fixtures by the test
| superuser; the site itself as gms_staff, so RLS and the cases.* rules
| apply. Synthetic staff, offices, officials, cases and texts only.
*/

const CPY_REASON = 'Synthetic: the citizen meant the other office.';

/** A staff member who can sign in, with one role in force in $office. */
function cpyStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cpy';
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

/** A position in a unit of $office, and an official in it, linked to $staff if given; returns the official's id. */
function cpyOfficial(string $office, string $code, string $title, string $name, ?StaffUser $staff = null, bool $active = true): string
{
    $unit = DB::scalar('SELECT id FROM directory.units WHERE office_id = ?', [$office])
        ?? DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-1', 'Synthetic unit') RETURNING id", [$office]);
    $position = DB::scalar('INSERT INTO directory.positions (unit_id, code, title, rank) VALUES (?, ?, ?, 2) RETURNING id', [$unit, $code, $title]);

    return (string) DB::scalar(
        'INSERT INTO directory.officials (position_id, display_name, staff_user_id, active) VALUES (?, ?, ?, ?) RETURNING id',
        [$position, $name, $staff?->id, $active],
    );
}

/** $who's current authenticator code. */
function cpyCode(StaffUser $who): string
{
    return (new Google2FA)->getCurrentOtp((string) $who->getAppAuthenticationSecret());
}

/** @return list<array<string, mixed>> the case's parties as stored, oldest first */
function cpyStored(string $case): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            'SELECT office_id::text AS office, official_id::text AS official, removed_at IS NOT NULL AS removed, remove_reason FROM cases.case_parties WHERE case_id = ? ORDER BY added_at, id',
            [$case],
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cpy');
    $this->approver = $this->staff('Approver Cpy');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CPY-A', 'Synthetic Office Cpy A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CPY-B', 'Synthetic Office Cpy B') RETURNING id");
    $this->closed = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-CPY-C', 'Synthetic Office Cpy C', false) RETURNING id");
    $this->officer = cpyStaff('officer.cpy@gms.invalid', 'case_officer', $this->officeA);
    $this->supervisor = cpyStaff('supervisor.cpy@gms.invalid', 'supervisor', $this->officeA);
    $this->appellate = cpyStaff('appellate.cpy@gms.invalid', 'appellate_officer', $this->officeA);

    $this->clerk = cpyOfficial($this->officeB, 'P-CLERK', 'Synthetic clerk', 'Synthetic Clerk Cpy');
    $this->gone = cpyOfficial($this->officeB, 'P-GONE', 'Synthetic retired post', 'Synthetic Gone Cpy', active: false);
    $this->self = cpyOfficial($this->officeA, 'P-SELF', 'Synthetic officer post', 'Synthetic Officer Cpy', $this->officer);

    $this->case = $this->case('GMS-2019-510001', $this->officeA);
    DB::statement('SET ROLE gms_staff');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets the officer name an office with its official, or an unknown official, and lists them', function () {
    $this->actingAs($this->appellate);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Who the case is about', 'No office or official is named yet.', 'Sensitivity changes'])
        ->assertActionHidden('add_party')->assertActionHidden('remove_party');

    $this->actingAs($this->officer);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('add_party', data: [...['office' => $this->officeB, 'official' => $this->clerk], ...$data]);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('add_party')
        ->assertActionHidden('remove_party')
        ->assertActionExists('add_party', fn (Action $a): bool => $a->getModalDescription() === 'The official named, and their direct line manager, no longer see the case from now on. If that is you, you lose sight of it too.');
    $page = Livewire::test(CasePage::class, ['case' => $this->case])->instance();
    expect((fn (string $office): array => $this->officialsOf($office))->call($page, $this->officeB))
        ->toBe([$this->clerk => 'Synthetic Clerk Cpy, Synthetic clerk', 'unknown' => 'An unknown official']);
    $try(['office' => $this->closed, 'official' => 'unknown'])->assertHasActionErrors(['office' => 'in', 'official' => 'in']);
    $try(['office' => '', 'official' => ''])->assertHasActionErrors(['office' => 'required', 'official' => 'required']);
    $try(['official' => $this->gone])->assertHasActionErrors(['official' => 'in']);
    $try(['official' => $this->self])->assertHasActionErrors(['official' => 'in']);
    expect(cpyStored($this->case))->toBe([]);

    $try([])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Who the case is about', 'Synthetic Office Cpy B: Synthetic Clerk Cpy', 'Named by Staff officer.cpy@gms.invalid, as Case officer, ', 'Sensitivity changes'])
        ->assertDontSee('No office or official is named yet.');
    $try(['official' => 'unknown'])
        ->assertHasNoActionErrors()
        ->assertSeeInOrder(['Synthetic Office Cpy B: Synthetic Clerk Cpy', 'Synthetic Office Cpy B: an unknown official']);

    expect(cpyStored($this->case))->toBe([
        ['office' => $this->officeB, 'official' => $this->clerk, 'removed' => false, 'remove_reason' => null],
        ['office' => $this->officeB, 'official' => null, 'removed' => false, 'remove_reason' => null],
    ]);
});

it('sends the officer back to My work when they name themselves', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('add_party', data: ['office' => $this->officeA, 'official' => $this->self])
        ->assertHasNoActionErrors()
        ->assertRedirect(MyWorkPage::getUrl());

    expect(cpyStored($this->case)[0]['official'])->toBe($this->self);
});

it('lets a supervisor remove a party named in error, with a reason and an authenticator code', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])->callAction('add_party', data: ['office' => $this->officeB, 'official' => $this->clerk]);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('remove_party');
    DB::statement('RESET ROLE');
    $party = (string) DB::scalar('SELECT id FROM cases.case_parties WHERE case_id = ?', [$this->case]);
    DB::statement('SET ROLE gms_staff');

    $this->actingAs($this->supervisor);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('remove_party', data: [...['party' => $party, 'reason' => CPY_REASON], ...$data]);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('remove_party')
        ->assertActionExists('remove_party', fn (Action $a): bool => $a->getModalDescription() === 'The official, and their line manager, may see the case again. The party, and why it was removed, are kept.');
    $try(['party' => '00000000-0000-7000-8000-000000510999', 'step_up_code' => '123456'])->assertHasActionErrors(['party' => 'in']);
    $try(['reason' => '', 'step_up_code' => '123456'])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => str_repeat('x', 1001), 'step_up_code' => '123456'])->assertHasActionErrors(['reason' => 'max']);
    $try(['step_up_code' => ''])->assertHasActionErrors(['step_up_code' => 'required']);
    $code = cpyCode($this->supervisor);
    $try(['step_up_code' => $code === '000000' ? '111111' : '000000'])
        ->assertNotified('That code is not right. Try the newest code.')
        ->assertActionMounted('remove_party');
    expect(cpyStored($this->case)[0]['removed'])->toBeFalse();

    $try(['step_up_code' => $code])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSee('No office or official is named yet.')
        ->assertActionHidden('remove_party');
    expect(cpyStored($this->case))->toBe([['office' => $this->officeB, 'official' => $this->clerk, 'removed' => true, 'remove_reason' => CPY_REASON]]);
});
