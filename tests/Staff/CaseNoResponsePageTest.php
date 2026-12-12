<?php

use App\Actions\Cases\RequestNoResponseClosure;
use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part j: closing a case for no response (issue #476),
| over RequestNoResponseClosure, DecideNoResponseRequest, T20 and
| ListNoResponseRequests (#366, Q143). The officer asks; a supervisor
| approves, declines or closes directly. Fixtures by the test superuser;
| the site itself as gms_staff, so RLS and the rules apply. Synthetic
| staff, offices, cases and texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cnrStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cnr';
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

/**
 * A case awaiting the citizen in $office, accepted by $officer, whose
 * question went $days days ago with no notice channel, so the 28-day
 * no-reply period has passed when $days is more than 28.
 */
function cnrCase(string $reference, string $office, StaffUser $officer, int $days): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'awaiting_citizen' WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$id, $office, $officer->id],
    );
    $message = (string) DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', 'Synthetic: please send the permit number.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [$officer->id, $id],
    );
    DB::insert(
        'INSERT INTO messaging.information_requests (case_id, message_id, requested_by, opened_at) VALUES (?, ?, ?, clock_timestamp() - make_interval(days => ?))',
        [$id, $message, $officer->id, $days],
    );

    return $id;
}

/** Reads as the test superuser, then goes back to gms_staff. */
function cnrAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** The officer's request, made as the officer. */
function cnrRequest(): string
{
    return app(RequestNoResponseClosure::class)->handle(test()->officer, test()->case);
}

/** @return array{0: string, 1: ?string, 2: ?string, 3: ?string, 4: ?string} the case's state and closure reason, and its newest request's decision, decider and decline reason */
function cnrState(): array
{
    return cnrAsOwner(fn () => [
        (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [test()->case]),
        DB::scalar('SELECT closure_reason FROM cases.cases WHERE id = ?', [test()->case]),
        DB::scalar('SELECT decision FROM cases.no_response_requests WHERE case_id = ? ORDER BY requested_at DESC LIMIT 1', [test()->case]),
        DB::scalar('SELECT decided_by::text FROM cases.no_response_requests WHERE case_id = ? ORDER BY requested_at DESC LIMIT 1', [test()->case]),
        DB::scalar('SELECT decline_reason FROM cases.no_response_requests WHERE case_id = ? ORDER BY requested_at DESC LIMIT 1', [test()->case]),
    ]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cnr');
    $this->approver = $this->staff('Approver Cnr');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CNR-A', 'Synthetic Office Cnr') RETURNING id");
    $this->officer = cnrStaff('officer.cnr@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = cnrStaff('supervisor.cnr@gms.invalid', 'supervisor', $this->office);

    $this->case = cnrCase('GMS-2019-476001', $this->office, $this->officer, 29);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets the officer ask to close for no response, and lists the request waiting for a supervisor', function () {
    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('No one has asked to close this case for no response.')
        ->assertActionVisible('close_no_response')
        ->assertActionHidden('request_no_response')
        ->assertActionHidden('approve_no_response')
        ->assertActionHidden('decline_no_response');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('close_no_response')
        ->callAction('request_no_response')
        ->assertNotified('Saved');

    expect(cnrState())->toBe(['awaiting_citizen', null, null, null, null])
        ->and(cnrAsOwner(fn () => DB::select('SELECT requested_by FROM cases.no_response_requests WHERE case_id = ?', [$this->case])))
        ->toEqual([(object) ['requested_by' => $this->officer->id]]);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('request_no_response')
        ->assertActionHidden('approve_no_response')
        ->assertSeeInOrder(['No-response requests', 'Asked by Staff officer.cnr@gms.invalid', 'Waiting for a decision', 'Internal notes']);

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('approve_no_response')
        ->assertActionVisible('decline_no_response')
        ->assertActionHidden('close_no_response');
});

it('refuses the request before the no-reply period has passed', function () {
    DB::statement('RESET ROLE');
    $early = cnrCase('GMS-2019-476002', $this->office, $this->officer, 2);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $early])
        ->callAction('request_no_response')
        ->assertNotified('Not changed');

    expect(cnrAsOwner(fn () => DB::scalar('SELECT count(*) FROM cases.no_response_requests WHERE case_id = ?', [$early])))->toBe(0);
});

it('approves the waiting request, and the case closes for no response', function () {
    cnrRequest();
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('approve_no_response')
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Closed'])
        ->assertActionHidden('approve_no_response')
        ->assertActionHidden('close_no_response');

    expect(cnrState())->toBe(['closed', 'no_response', 'approved', $this->supervisor->id, null]);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['No-response requests', 'Approved: the case was closed for no response', '· Staff supervisor.cnr@gms.invalid', 'Internal notes']);

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('request_no_response');
});

it('declines the waiting request with a reason, and the officer may ask again', function () {
    cnrRequest();
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('decline_no_response', data: ['reason' => 'Too short'])
        ->assertHasActionErrors(['reason' => 'min']);
    expect(cnrState())->toBe(['awaiting_citizen', null, null, null, null]);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('decline_no_response', data: ['reason' => 'Synthetic: the citizen phoned the office last week.'])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertActionHidden('decline_no_response')
        ->assertActionVisible('close_no_response');

    expect(cnrState())->toBe(['awaiting_citizen', null, 'declined', $this->supervisor->id, 'Synthetic: the citizen phoned the office last week.']);

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('request_no_response')
        ->assertSeeInOrder(['No-response requests', 'Declined', 'Why it was declined: Synthetic: the citizen phoned the office last week.', 'Internal notes']);
});

it('lets a supervisor close directly when no request waits, and one with both roles does the same', function () {
    DB::statement('RESET ROLE');
    $both = cnrStaff('both.cnr@gms.invalid', 'case_officer', $this->office);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'supervisor', 'office', ?, ?, ?)",
        [$both->id, $this->office, $this->granter, $this->approver],
    );
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($both);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('close_no_response')
        ->assertActionHidden('request_no_response');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('close_no_response')
        ->assertNotified('Saved')
        ->assertActionHidden('close_no_response');

    expect(cnrState())->toBe(['closed', 'no_response', null, null, null]);
});
