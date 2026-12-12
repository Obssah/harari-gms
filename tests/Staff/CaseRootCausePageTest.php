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
| The C05 case page, part cc: the case's root cause (issue #514; C16;
| issue #307; Q114). Fixtures by the test superuser; the site itself as
| gms_staff, so RLS and cases.tag_root_cause apply. Synthetic staff,
| offices, cases and root causes only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function crcStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-crc';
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

/** A case in $state in $office, accepted by $officer. */
function crcCase(string $reference, string $office, StaffUser $officer, string $state = 'investigation'): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$id, $office, $officer->id],
    );

    return $id;
}

/** @return list<string> when the case's tags were given, oldest first, as stored */
function crcTaggedAt(string $case): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): string => $row->tagged_at, DB::select(
            'SELECT tagged_at FROM cases.root_cause_tags WHERE case_id = ? ORDER BY tagged_at, id',
            [$case],
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Crc');
    $this->approver = $this->staff('Approver Crc');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CRC-A', 'Synthetic Office Crc') RETURNING id");
    $this->officer = crcStaff('officer.crc@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = crcStaff('supervisor.crc@gms.invalid', 'supervisor', $this->office);
    $this->triage = crcStaff('triage.crc@gms.invalid', 'triage_officer', $this->office);
    $this->appellate = crcStaff('appellate.crc@gms.invalid', 'appellate_officer', $this->office);

    $this->case = crcCase('GMS-2019-514001', $this->office, $this->officer);
    $this->inTriage = crcCase('GMS-2019-514002', $this->office, $this->officer, 'triage');
    DB::insert("INSERT INTO config.root_causes (code, kind, label, active) VALUES
        ('crc_late', 'service', 'Synthetic: a late service', true),
        ('crc_rule', 'regulation', 'Synthetic: an unclear rule', true),
        ('crc_old', 'law', 'Synthetic: a retired cause', false)");

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers the root cause to case-handling staff once the case has left triage', function () {
    expect(CasePage::rootCauseKinds())->toBe(['law' => 'Law', 'regulation' => 'Regulation', 'service' => 'Service', 'conduct' => 'Staff conduct', 'other' => 'Other']);

    $this->actingAs($this->appellate);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Root cause', 'The case has no root cause yet.', 'Hold requests'])
        ->assertActionHidden('tag_root_cause');

    $this->actingAs($this->triage);
    Livewire::test(CasePage::class, ['case' => $this->inTriage])->assertActionHidden('tag_root_cause');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->inTriage])->assertActionHidden('tag_root_cause');
    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('tag_root_cause')
        ->assertActionExists('tag_root_cause', fn (Action $a): bool => $a->getModalDescription() === 'The root cause you pick replaces the case\'s root cause; the one it replaces stays in the list. Corrective actions are opened for root causes.')
        ->instance();
    expect((fn (): array => $this->taggableRootCauses())->call($page))
        ->toBe(['crc_rule' => 'Synthetic: an unclear rule', 'crc_late' => 'Synthetic: a late service']);
});

it('sets the root cause, lists it, and keeps the one it replaced', function () {
    $this->actingAs($this->officer);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction('tag_root_cause', data: $data);

    $try(['root_cause' => 'crc_old'])->assertHasActionErrors(['root_cause' => 'in']);
    $try(['root_cause' => ''])->assertHasActionErrors(['root_cause' => 'required']);
    expect(crcTaggedAt($this->case))->toBe([]);

    $after = $try(['root_cause' => 'crc_late'])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Root cause', 'Synthetic: a late service (Service)', 'The root cause now', 'Staff officer.crc@gms.invalid, as Case officer, ', 'Hold requests'])
        ->instance();
    expect((fn (): array => $this->taggableRootCauses())->call($after))->toBe(['crc_rule' => 'Synthetic: an unclear rule']);
    $try(['root_cause' => 'crc_late'])->assertHasActionErrors(['root_cause' => 'in']);

    $this->actingAs($this->supervisor);
    $try(['root_cause' => 'crc_rule'])->assertHasNoActionErrors()->assertNotified('Saved');

    [$first, $second] = crcTaggedAt($this->case);
    $this->actingAs($this->appellate);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder([
            'Root cause',
            'Synthetic: an unclear rule (Regulation)', 'The root cause now', 'Staff supervisor.crc@gms.invalid, as Supervisor, '.MyWorkPage::time($second),
            'Synthetic: a late service (Service)', 'Replaced', 'Staff officer.crc@gms.invalid, as Case officer, '.MyWorkPage::time($first),
            'Hold requests',
        ]);
});
