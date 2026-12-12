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
| The C05 case page, part h: routing a case to its lead office (T3) and
| transferring it to another office (T6) (issue #472), over TransitionCase
| (#164). Fixtures by the test superuser; the site itself as gms_staff, so
| RLS and the rules apply. Synthetic staff, offices and cases only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function crtStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-crt';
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

/** A case in $state in $office, accepted by $officer when one is given. */
function crtCase(string $reference, string $state, string $office, ?StaffUser $officer = null): string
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

/** Reads as the test superuser, then goes back to gms_staff. */
function crtAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return array{0: string, 1: ?string, 2: int} the case's state, lead office and transfers */
function crtWhere(string $case): array
{
    return crtAsOwner(fn () => array_values((array) DB::selectOne('SELECT state, lead_office_id, transfer_count FROM cases.cases WHERE id = ?', [$case])));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Crt');
    $this->approver = $this->staff('Approver Crt');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CRT-A', 'Synthetic Office Crt A') RETURNING id");
    $this->other = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CRT-B', 'Synthetic Office Crt B') RETURNING id");
    $this->closed = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-CRT-C', 'Synthetic Office Crt C', false) RETURNING id");
    $this->triage = crtStaff('triage.crt@gms.invalid', 'triage_officer', $this->office);
    $this->officer = crtStaff('officer.crt@gms.invalid', 'case_officer', $this->office);

    $this->inTriage = crtCase('GMS-2019-472001', 'triage', $this->office);
    $this->open = crtCase('GMS-2019-472002', 'investigation', $this->office, $this->officer);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers routing to the triage officer and the transfer to the officer', function () {
    $this->actingAs($this->triage);
    Livewire::test(CasePage::class, ['case' => $this->inTriage])
        ->assertActionVisible('route_case')
        ->assertActionHidden('transfer_case');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->open])
        ->assertActionVisible('transfer_case')
        ->assertActionHidden('route_case')
        ->assertActionExists('transfer_case', fn (Action $action): bool => str_contains((string) $action->getModalDescription(), 'It has been transferred 0 times;'));

    expect(CasePage::transferReasons())->toBe([
        'wrong_office' => 'Another office is responsible',
        'needs_expertise' => 'It needs another office\'s expertise',
        'conflict_of_interest' => 'A conflict of interest in this office',
    ]);
});

it('routes the case to an active office as its lead office', function () {
    $this->actingAs($this->triage);

    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->inTriage])->callAction('route_case', data: $data);

    $try(['office' => null])->assertHasActionErrors(['office' => 'required']);
    $try(['office' => $this->closed])->assertHasActionErrors(['office' => 'in']);
    expect(crtWhere($this->inTriage))->toBe(['triage', $this->office, 0]);

    $try(['office' => $this->office])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertNoRedirect()
        ->assertSeeInOrder(['Where the case is', 'Assigned'])
        ->assertActionHidden('route_case');

    expect(crtWhere($this->inTriage))->toBe(['assigned', $this->office, 0]);
});

it('transfers the case with a reason, and takes the officer to My work once it is out of their sight', function () {
    $this->actingAs($this->officer);

    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->open])
        ->callAction('transfer_case', data: [...['office' => $this->other, 'reason' => 'needs_expertise'], ...$data]);

    $try(['office' => null])->assertHasActionErrors(['office' => 'required']);
    $try(['office' => $this->closed])->assertHasActionErrors(['office' => 'in']);
    $try(['reason' => null])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => 'too_busy'])->assertHasActionErrors(['reason' => 'in']);
    expect(crtWhere($this->open))->toBe(['investigation', $this->office, 0]);

    $try([])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertRedirect(MyWorkPage::getUrl());

    expect(crtWhere($this->open))->toBe(['assigned', $this->other, 1])
        ->and(crtAsOwner(fn () => DB::scalar("SELECT data->>'reason_code' FROM audit.events WHERE case_id = ? AND action = 'case.state_changed' AND actor_ref = ?", [$this->open, $this->officer->id])))->toBe('needs_expertise');
});
