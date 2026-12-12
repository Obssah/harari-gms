<?php

use App\Actions\Cases\RequestHold;
use App\Domain\Cases\HoldReason;
use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part i: hold requests (issue #474), over RequestHold,
| DecideHoldRequest and ListHoldRequests (#364, Q142). The officer asks; a
| supervisor approves or declines. Fixtures by the test superuser; the
| site itself as gms_staff, so RLS and the rules apply. Synthetic staff,
| offices, cases and texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function chqStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-chq';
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

/** A case in investigation in $office, accepted by $officer. */
function chqCase(string $reference, string $office, StaffUser $officer): string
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

/** Reads as the test superuser, then goes back to gms_staff. */
function chqAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** A day counted from today in Addis Ababa, as Y-m-d. */
function chqDay(int $days): string
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay()->addDays($days)->toDateString();
}

/** The officer's hold request, made as the officer. */
function chqRequest(): string
{
    return app(RequestHold::class)->handle(
        test()->officer, test()->case, HoldReason::StatutoryProcess, 'Synthetic: waiting for the land survey.', 'en', CarbonImmutable::parse(chqDay(10)),
    );
}

/** @return array{0: string, 1: ?string, 2: ?string, 3: ?string} the case's state, and its request's decision, decline reason and open hold's review date */
function chqState(): array
{
    return chqAsOwner(fn () => [
        (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [test()->case]),
        DB::scalar('SELECT decision FROM cases.hold_requests WHERE case_id = ? ORDER BY requested_at DESC LIMIT 1', [test()->case]),
        DB::scalar('SELECT decline_reason FROM cases.hold_requests WHERE case_id = ? ORDER BY requested_at DESC LIMIT 1', [test()->case]),
        DB::scalar('SELECT review_on::text FROM cases.holds WHERE case_id = ? AND ended_at IS NULL', [test()->case]),
    ]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Chq');
    $this->approver = $this->staff('Approver Chq');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CHQ-A', 'Synthetic Office Chq') RETURNING id");
    $this->officer = chqStaff('officer.chq@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = chqStaff('supervisor.chq@gms.invalid', 'supervisor', $this->office);

    $this->case = chqCase('GMS-2019-474001', $this->office, $this->officer);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets the officer ask for a hold, and lists the request waiting for a supervisor', function () {
    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('No one has asked to put this case on hold.')
        ->assertActionHidden('request_hold')
        ->assertActionHidden('approve_hold');

    DB::statement('RESET ROLE');
    $both = chqStaff('both.chq@gms.invalid', 'case_officer', $this->office);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'supervisor', 'office', ?, ?, ?)",
        [$both->id, $this->office, $this->granter, $this->approver],
    );
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($both);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('put_on_hold')
        ->assertActionHidden('request_hold');

    $this->actingAs($this->officer);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('request_hold', data: [...['reason' => 'court_case', 'public_reason' => 'Synthetic: the matter is before the woreda court.', 'language' => 'am', 'review_on' => chqDay(12)], ...$data]);

    $try(['reason' => null])->assertHasActionErrors(['reason' => 'required']);
    $try(['public_reason' => ''])->assertHasActionErrors(['public_reason' => 'required']);
    $try(['review_on' => chqDay(31)])->assertHasActionErrors(['review_on' => 'before_or_equal']);
    expect(chqState())->toBe(['investigation', null, null, null]);

    $try([])->assertHasNoActionErrors()->assertNotified('Saved');

    expect(chqState())->toBe(['investigation', null, null, null])
        ->and(chqAsOwner(fn () => DB::select('SELECT reason_code, public_reason, language, review_on::text AS review_on, requested_by FROM cases.hold_requests WHERE case_id = ?', [$this->case])))
        ->toEqual([(object) ['reason_code' => 'court_case', 'public_reason' => 'Synthetic: the matter is before the woreda court.', 'language' => 'am', 'review_on' => chqDay(12), 'requested_by' => $this->officer->id]]);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('request_hold')
        ->assertActionHidden('approve_hold')
        ->assertSeeInOrder([
            'Hold requests',
            'A court case, review on '.chqDay(12).', asked by Staff officer.chq@gms.invalid',
            'Waiting for a decision',
            'Public reason, for the citizen',
            '· Amharic',
            'Synthetic: the matter is before the woreda court.',
            'Internal notes',
        ]);
});

it('approves the waiting request, with the date asked for or a new one', function () {
    chqRequest();
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('approve_hold')
        ->assertActionVisible('decline_hold')
        ->callAction('approve_hold', data: ['review_on' => chqDay(31)])
        ->assertHasActionErrors(['review_on' => 'before_or_equal']);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('approve_hold', data: ['review_on' => chqDay(20)])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'On hold'])
        ->assertActionHidden('approve_hold');

    expect(chqState())->toBe(['on_hold', 'approved', null, chqDay(20)]);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Hold requests', 'Approved', '· Staff supervisor.chq@gms.invalid', 'Internal notes']);
});

it('keeps the date asked for when the supervisor gives none', function () {
    chqRequest();
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('approve_hold', data: ['review_on' => null])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved');

    expect(chqState())->toBe(['on_hold', 'approved', null, chqDay(10)]);
});

it('declines the waiting request with a reason, and the officer may ask again', function () {
    chqRequest();
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('decline_hold', data: ['reason' => 'Too short'])
        ->assertHasActionErrors(['reason' => 'min']);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('decline_hold', data: ['reason' => 'Synthetic: the survey is not a statutory process.'])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertActionHidden('decline_hold');

    expect(chqState())->toBe(['investigation', 'declined', 'Synthetic: the survey is not a statutory process.', null]);

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('request_hold')
        ->assertSeeInOrder(['Hold requests', 'Declined', 'Why it was declined: Synthetic: the survey is not a statutory process.', 'Internal notes']);
});
