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
| The C05 case page, part bb: who has had the case, and handing it to
| another officer (issue #512; issue #232; Q84). Fixtures by the test
| superuser; the site itself as gms_staff, so RLS and the cases.* rules
| apply. Synthetic staff, offices, cases and texts only.
*/

const CHV_REASON = 'Synthetic: the officer is on leave for two months.';

/** A staff member who can sign in, with one role in force in $office. */
function chvStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-chv';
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

/** A case under investigation in $office, accepted by $officer two days ago. */
function chvCase(string $reference, string $office, StaffUser $officer): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        "INSERT INTO cases.assignments (case_id, office_id, officer_id, assigned_at, accepted_at) VALUES (?, ?, ?, now() - interval '2 days', now() - interval '2 days')",
        [$id, $office, $officer->id],
    );

    return $id;
}

/** @return list<array<string, mixed>> the case's assignments as stored, oldest first */
function chvStored(string $case): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            'SELECT officer_id, assigned_at, ended_at FROM cases.assignments WHERE case_id = ? ORDER BY assigned_at, id',
            [$case],
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Chv');
    $this->approver = $this->staff('Approver Chv');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CHV-A', 'Synthetic Office Chv') RETURNING id");
    $this->officer = chvStaff('officer.chv@gms.invalid', 'case_officer', $this->office);
    $this->colleague = chvStaff('colleague.chv@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = chvStaff('supervisor.chv@gms.invalid', 'supervisor', $this->office);
    $this->appellate = chvStaff('appellate.chv@gms.invalid', 'appellate_officer', $this->office);

    $this->case = chvCase('GMS-2019-512001', $this->office, $this->officer);
    $this->registered = $this->case('GMS-2019-512002', $this->office);
    $this->routed = $this->case('GMS-2019-512003', $this->office);
    DB::insert('INSERT INTO cases.assignments (case_id, office_id) VALUES (?, ?)', [$this->routed, $this->office]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('shows who has the case, and offers the handover only to a supervisor when there is an officer', function () {
    [$first] = chvStored($this->case);

    $this->actingAs($this->appellate);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Who has had the case', 'Synthetic Office Chv: Staff officer.chv@gms.invalid', 'From '.MyWorkPage::time($first['assigned_at']).', and has it now', 'Who the case is about'])
        ->assertDontSee('Handed over by')
        ->assertDontSee('Why:')
        ->assertActionHidden('hand_over_case');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('hand_over_case');

    Livewire::test(CasePage::class, ['case' => $this->routed])
        ->assertSeeInOrder(['Who has had the case', 'Synthetic Office Chv: no officer has accepted it', 'Who the case is about']);

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->routed])->assertActionHidden('hand_over_case');
    Livewire::test(CasePage::class, ['case' => $this->registered])
        ->assertSeeInOrder(['Who has had the case', 'The case has not been given to an office yet.', 'Who the case is about'])
        ->assertActionHidden('hand_over_case');
    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('hand_over_case')
        ->assertActionExists('hand_over_case', fn (Action $a): bool => $a->getModalDescription() === 'The officer you pick has the case at once, and the officer who had it no longer does. The state, the lead office and the clocks stay as they are.')
        ->instance();
    expect((fn (): array => $this->handoverCandidates())->call($page))->toBe([$this->colleague->id => 'Staff colleague.chv@gms.invalid']);
});

it('hands the case to another officer, with a reason, and lists the handover', function () {
    $this->actingAs($this->supervisor);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('hand_over_case', data: [...['officer' => $this->colleague->id, 'reason' => CHV_REASON], ...$data]);

    $try(['officer' => $this->officer->id])->assertHasActionErrors(['officer' => 'in']);
    $try(['officer' => $this->supervisor->id])->assertHasActionErrors(['officer' => 'in']);
    $try(['officer' => '', 'reason' => ''])->assertHasActionErrors(['officer' => 'required', 'reason' => 'required']);
    $try(['reason' => str_repeat('x', 1001)])->assertHasActionErrors(['reason' => 'max']);
    expect(array_column(chvStored($this->case), 'officer_id'))->toBe([$this->officer->id]);

    $after = $try([])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Who has had the case', 'Synthetic Office Chv: Staff officer.chv@gms.invalid', 'Synthetic Office Chv: Staff colleague.chv@gms.invalid',
            'Handed over by Staff supervisor.chv@gms.invalid, as Supervisor', 'Why: '.CHV_REASON, 'Who the case is about'])
        ->instance();
    expect((fn (): array => $this->handoverCandidates())->call($after))->toBe([$this->officer->id => 'Staff officer.chv@gms.invalid']);

    [$first, $second] = chvStored($this->case);
    expect([$first['officer_id'], $second['officer_id'], $second['ended_at']])->toBe([$this->officer->id, $this->colleague->id, null]);

    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder([
            'Staff officer.chv@gms.invalid', 'From '.MyWorkPage::time($first['assigned_at']).' to '.MyWorkPage::time((string) $first['ended_at']),
            'Staff colleague.chv@gms.invalid', 'From '.MyWorkPage::time($second['assigned_at']).', and has it now',
        ])
        ->instance();
    expect((fn (): array => $this->handoverCandidates())->call($page))->toBe([$this->officer->id => 'Staff officer.chv@gms.invalid']);
});
