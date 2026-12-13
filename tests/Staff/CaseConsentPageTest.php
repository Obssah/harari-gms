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
| The C05 case page: the represented person's consent (issue #534), over
| ShowRepresentation and RecordRepresentationConsent (#392, A06, Q155).
| Fixtures by the test superuser; the site itself as gms_staff, so RLS
| and the rules apply. Synthetic staff, offices and cases only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function rcnStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-rcn';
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

/** A case in $office, filed by $filedBy. */
function rcnCase(string $reference, string $office, string $filedBy): string
{
    return (string) DB::scalar(
        'INSERT INTO cases.cases (reference, lead_office_id, filed_by) VALUES (?, ?, ?) RETURNING id',
        [$reference, $office, $filedBy],
    );
}

/** Reads as the test superuser, then goes back to gms_staff. */
function rcnAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rcn');
    $this->approver = $this->staff('Approver Rcn');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RCN-A', 'Synthetic Office Rcn') RETURNING id");
    $this->officer = rcnStaff('officer.rcn@gms.invalid', 'case_officer', $this->office);
    $this->triage = rcnStaff('triage.rcn@gms.invalid', 'triage_officer', $this->office);

    $this->case = rcnCase('GMS-2019-534001', $this->office, 'representative');
    $this->self = rcnCase('GMS-2019-534002', $this->office, 'self');
    $this->recorded = rcnCase('GMS-2019-534003', $this->office, 'representative');
    DB::update(
        "UPDATE identity.representations SET consent_recorded_at = '2019-05-02 09:30:00+03', consent_how = 'letter', consent_recorded_by = ?, consent_recorded_role = 'supervisor' WHERE case_id = ?",
        [$this->officer->id, $this->recorded],
    );

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('records how the represented person consented, once', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['How it was filed', 'Language', 'Represented person\'s consent', 'Not recorded yet', 'Resolution proposals'])
        ->assertActionVisible('record_consent')
        ->assertActionExists('record_consent', fn (Action $action): bool => $action->getModalDescription() === 'The case was filed by a representative. Record how the person they represent said they agree to it. Consent is recorded once.')
        ->callAction('record_consent', data: ['how' => ''])
        ->assertHasActionErrors(['how' => 'required']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('record_consent', data: ['how' => 'email'])
        ->assertHasActionErrors(['how' => 'in']);
    expect(rcnAsOwner(fn () => DB::scalar('SELECT consent_recorded_at FROM identity.representations WHERE case_id = ?', [$this->case])))->toBeNull();

    $this->travelTo(now()->setMicrosecond(0));
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('record_consent', data: ['how' => 'phone'])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Represented person\'s consent', 'Recorded '.MyWorkPage::time(now()->toIso8601String()).', by phone'])
        ->assertDontSee('Not recorded yet')
        ->assertDontSee('The represented person\'s consent is not recorded yet.')
        ->assertActionHidden('record_consent');

    expect(rcnAsOwner(fn () => DB::selectOne('SELECT consent_how AS how, consent_recorded_by::text AS by, consent_recorded_role AS role FROM identity.representations WHERE case_id = ?', [$this->case])))
        ->toEqual((object) ['how' => 'phone', 'by' => $this->officer->id, 'role' => 'case_officer']);
});

it('offers the three ways of consenting', function () {
    expect(CasePage::consentHows())->toBe(['in_person' => 'in person', 'phone' => 'by phone', 'letter' => 'by letter']);

    $this->actingAs($this->triage);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('record_consent', data: ['how' => 'in_person'])
        ->assertNotified('Saved')
        ->assertSee(', in person');
});

it('shows a recorded consent, and offers no second one', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->recorded])
        ->assertSeeInOrder(['Represented person\'s consent', 'Recorded '.MyWorkPage::time('2019-05-02 09:30:00+03').', by letter'])
        ->assertActionHidden('record_consent');
});

it('does not record a consent recorded by someone else while the form was open', function () {
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])->mountAction('record_consent');
    rcnAsOwner(fn () => DB::update(
        "UPDATE identity.representations SET consent_recorded_at = now(), consent_how = 'letter', consent_recorded_by = ?, consent_recorded_role = 'triage_officer' WHERE case_id = ?",
        [$this->triage->id, $this->case],
    ));

    $page->setActionData(['how' => 'phone'])->callMountedAction()->assertNotNotified('Saved');

    expect(rcnAsOwner(fn () => DB::scalar('SELECT consent_how FROM identity.representations WHERE case_id = ?', [$this->case])))->toBe('letter');
});

it('shows no consent on a case the filer filed themselves', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->self])
        ->assertSee('How it was filed')
        ->assertDontSee('Represented person\'s consent')
        ->assertActionHidden('record_consent');
});
