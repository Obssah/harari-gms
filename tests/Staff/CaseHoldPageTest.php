<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part e: asking the citizen for information (T7) and
| putting the case on hold (T9) (issue #466), over RequestInformation
| (#137) and PutOnHold (#154). Fixtures by the test superuser; the site
| itself as gms_staff, so RLS and the rules apply. Synthetic staff,
| offices, cases and messages only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function choStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-chd';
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

/** A case under investigation in $office, accepted by $officer. */
function choCase(string $reference, string $office, StaffUser $officer): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$id, $office, $officer->id],
    );

    return $id;
}

/** Runs $read as the test superuser and goes back to gms_staff. */
function choAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** A day counted from today in Addis Ababa, as Y-m-d. */
function choDay(int $days): string
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay()->addDays($days)->toDateString();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Chd');
    $this->approver = $this->staff('Approver Chd');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CHD-A', 'Synthetic Office Chd') RETURNING id");
    $this->officer = choStaff('officer.chd@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = choStaff('supervisor.chd@gms.invalid', 'supervisor', $this->office);

    $this->case = choCase('GMS-2019-466001', $this->office, $this->officer);
    $this->registered = $this->case('GMS-2019-466002', $this->office);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers asking the citizen to the officer, and the hold to the supervisor', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('request_information')
        ->assertActionHidden('put_on_hold');
    Livewire::test(CasePage::class, ['case' => $this->registered])
        ->assertActionHidden('request_information');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('put_on_hold')
        ->assertActionHidden('request_information');

    expect(CasePage::holdReasons())->toBe(['court_case' => 'A court case', 'statutory_process' => 'A statutory process']);
});

it('asks the citizen in their language, and shows the case waiting at once', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->mountAction('request_information')
        ->assertActionDataSet(['language' => 'en'])
        ->setActionData(['question' => '  [am] synthetic question: which kebele?  ', 'language' => 'am'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Awaiting citizen'])
        ->assertActionHidden('request_information')
        ->assertActionVisible('cancel_request');

    expect(choAsOwner(fn () => [
        DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->case]),
        DB::select(
            'SELECT m.body, m.language, m.author_role, r.requested_by FROM messaging.information_requests r JOIN messaging.messages m ON m.id = r.message_id WHERE r.case_id = ? AND r.ended_at IS NULL',
            [$this->case],
        ),
        DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'case.state_changed' AND case_id = ? AND actor_ref = ?", [$this->case, $this->officer->id]),
    ]))->toEqual([
        'awaiting_citizen',
        [(object) ['body' => '[am] synthetic question: which kebele?', 'language' => 'am', 'author_role' => 'case_officer', 'requested_by' => $this->officer->id]],
        1,
    ]);
});

it('asks for the question and a known language', function () {
    $this->actingAs($this->officer);

    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction('request_information', data: $data);

    $try(['question' => '', 'language' => 'en'])->assertHasActionErrors(['question' => 'required']);
    $try(['question' => str_repeat('a', 4001), 'language' => 'en'])->assertHasActionErrors(['question' => 'max']);
    $try(['question' => 'Synthetic question?', 'language' => 'fr'])->assertHasActionErrors(['language' => 'in']);
    $try(['question' => 'Synthetic question?', 'language' => null])->assertHasActionErrors(['language' => 'required']);

    expect(choAsOwner(fn () => DB::scalar('SELECT count(*) FROM messaging.information_requests WHERE case_id = ?', [$this->case])))->toBe(0);
});

it('puts the case on hold with its public reason and review date', function () {
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->mountAction('put_on_hold')
        ->assertActionDataSet(['language' => 'en'])
        ->setActionData(['reason' => 'court_case', 'public_reason' => 'Synthetic: the matter is before the woreda court.', 'review_on' => choDay(7)])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'On hold'])
        ->assertActionHidden('put_on_hold')
        ->assertActionVisible('resume_case');

    expect(choAsOwner(fn () => [
        DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->case]),
        DB::select(
            'SELECT h.reason_code, h.review_on::text AS review_on, h.placed_by, m.body, m.language, m.author_role FROM cases.holds h JOIN messaging.messages m ON m.id = h.message_id WHERE h.case_id = ? AND h.ended_at IS NULL',
            [$this->case],
        ),
    ]))->toEqual([
        'on_hold',
        [(object) ['reason_code' => 'court_case', 'review_on' => choDay(7), 'placed_by' => $this->supervisor->id, 'body' => 'Synthetic: the matter is before the woreda court.', 'language' => 'en', 'author_role' => 'supervisor']],
    ]);
});

it('asks for the reason, the public reason, and a review date within 30 days', function () {
    $this->actingAs($this->supervisor);

    $hold = ['reason' => 'statutory_process', 'public_reason' => 'Synthetic: waiting for the land survey.', 'language' => 'en', 'review_on' => choDay(30)];
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction('put_on_hold', data: [...$hold, ...$data]);

    $try(['reason' => null])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => 'holiday'])->assertHasActionErrors(['reason' => 'in']);
    $try(['public_reason' => ''])->assertHasActionErrors(['public_reason' => 'required']);
    $try(['public_reason' => str_repeat('a', 4001)])->assertHasActionErrors(['public_reason' => 'max']);
    $try(['review_on' => null])->assertHasActionErrors(['review_on' => 'required']);
    $try(['review_on' => choDay(0)])->assertHasActionErrors(['review_on' => 'after_or_equal']);
    $try(['review_on' => choDay(31)])->assertHasActionErrors(['review_on' => 'before_or_equal']);
    $try(['language' => 'fr'])->assertHasActionErrors(['language' => 'in']);

    expect(choAsOwner(fn () => DB::scalar('SELECT count(*) FROM cases.holds WHERE case_id = ?', [$this->case])))->toBe(0);

    $try([])->assertHasNoActionErrors()->assertNotified('Saved');
    expect(choAsOwner(fn () => DB::select('SELECT reason_code, review_on::text AS review_on FROM cases.holds WHERE case_id = ?', [$this->case])))
        ->toEqual([(object) ['reason_code' => 'statutory_process', 'review_on' => choDay(30)]]);
});
