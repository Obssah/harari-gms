<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part g: closing a case early (T4) (issue #470), over
| CloseEarly (#270): redirected to a body in the referral directory, or
| not accepted with what the citizen is told. Fixtures by the test
| superuser; the site itself as gms_staff, so RLS and the rules apply.
| Synthetic staff, offices, cases, referrals and texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cecStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cec';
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

/** A registered case in $office, in Afaan Oromoo. */
function cecCase(string $reference, string $office): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET locale = 'om' WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** Reads as the test superuser, then goes back to gms_staff. */
function cecAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<object> the case's early closure, with its referral's code */
function cecClosure(): array
{
    return cecAsOwner(fn () => DB::select(
        'SELECT c.state, c.closure_reason, e.reason_code, r.code AS referral, e.citizen_explanation, e.explanation_locale, e.closed_by
           FROM cases.cases c
           JOIN cases.early_closures e ON e.case_id = c.id
           LEFT JOIN directory.referral_destinations r ON r.id = e.referral_destination_id
          WHERE c.id = ?',
        [test()->case],
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cec');
    $this->approver = $this->staff('Approver Cec');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CEC-A', 'Synthetic Office Cec') RETURNING id");
    $this->triage = cecStaff('triage.cec@gms.invalid', 'triage_officer', $this->office);
    $this->officer = cecStaff('officer.cec@gms.invalid', 'case_officer', $this->office);
    DB::insert("INSERT INTO directory.referral_destinations (code, kind, name, contact, active) VALUES
        ('OMB-CEC', 'ombudsman', 'Synthetic ombudsman office', 'Synthetic: call 0000', true),
        ('HRC-CEC', 'human_rights', 'Synthetic human rights desk', 'Synthetic: call 0001', true),
        ('OLD-CEC', 'court', 'Synthetic retired court desk', 'Synthetic: closed', false)");

    $this->case = cecCase('GMS-2019-470001', $this->office);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers closing early to the triage officer only', function () {
    $this->actingAs($this->triage);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('redirect')
        ->assertActionVisible('not_accept');
    expect($page->instance()->caseLanguage())->toBe('Afaan Oromoo');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('redirect')
        ->assertActionHidden('not_accept');

    expect(CasePage::redirectReasons())->toBe([
        'another_body' => 'Another public body handles this',
        'court_matter' => 'A matter for the courts',
        'police_matter' => 'A matter for the police',
    ])->and(CasePage::notAcceptedReasons())->toBe([
        'outside_mandate' => 'Outside the office\'s mandate',
        'no_grievance' => 'No grievance is described',
        'already_decided' => 'Already decided, with nothing new',
        'abusive' => 'Abusive, or not a real grievance',
    ]);
});

it('redirects the citizen to an active referral, with or without more to say', function () {
    $this->actingAs($this->triage);

    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('redirect', data: [...['referral' => 'OMB-CEC', 'reason' => 'another_body'], ...$data]);

    $try(['referral' => null])->assertHasActionErrors(['referral' => 'required']);
    $try(['referral' => 'OLD-CEC'])->assertHasActionErrors(['referral' => 'in']);
    $try(['reason' => null])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => 'outside_mandate'])->assertHasActionErrors(['reason' => 'in']);
    $try(['explanation' => str_repeat('a', 4001)])->assertHasActionErrors(['explanation' => 'max']);
    expect(cecClosure())->toBe([]);

    $try([])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Closed', 'Closed because', 'Redirected'])
        ->assertActionHidden('redirect')
        ->assertActionHidden('not_accept');

    expect(cecClosure())->toEqual([(object) [
        'state' => 'closed', 'closure_reason' => 'redirected', 'reason_code' => 'another_body', 'referral' => 'OMB-CEC',
        'citizen_explanation' => null, 'explanation_locale' => null, 'closed_by' => $this->triage->id,
    ]]);
});

it('keeps what more the citizen is told about a redirection, in the case language', function () {
    $this->actingAs($this->triage);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('redirect', data: ['referral' => 'HRC-CEC', 'reason' => 'court_matter', 'explanation' => '[om] synthetic: take your papers to the desk.'])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved');

    expect(cecClosure())->toEqual([(object) [
        'state' => 'closed', 'closure_reason' => 'redirected', 'reason_code' => 'court_matter', 'referral' => 'HRC-CEC',
        'citizen_explanation' => '[om] synthetic: take your papers to the desk.', 'explanation_locale' => 'om', 'closed_by' => $this->triage->id,
    ]]);
});

it('does not accept a grievance, and tells the citizen why', function () {
    $this->actingAs($this->triage);

    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('not_accept', data: [...['reason' => 'no_grievance', 'explanation' => '[om] synthetic: this office cannot look into a private dispute.'], ...$data]);

    $try(['reason' => null])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => 'court_matter'])->assertHasActionErrors(['reason' => 'in']);
    $try(['explanation' => ''])->assertHasActionErrors(['explanation' => 'required']);
    $try(['explanation' => str_repeat('a', 4001)])->assertHasActionErrors(['explanation' => 'max']);
    expect(cecClosure())->toBe([]);

    $try([])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Closed', 'Closed because', 'Not accepted']);

    expect(cecClosure())->toEqual([(object) [
        'state' => 'closed', 'closure_reason' => 'not_accepted', 'reason_code' => 'no_grievance', 'referral' => null,
        'citizen_explanation' => '[om] synthetic: this office cannot look into a private dispute.', 'explanation_locale' => 'om', 'closed_by' => $this->triage->id,
    ]]);
});
