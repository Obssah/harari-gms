<?php

use App\Actions\Access\StaffAccounts;
use App\Filament\Admin\Pages\RoleRequestsPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D11 role requests page (issue #420; staff-console-map.md §5; Q92),
| over RequestRole, DecideRoleRequest and ListRoleRequests (#250), and the
| StaffAccounts read behind it. Fixtures by the test superuser; the site
| itself as gms_staff. Synthetic people and offices only.
*/

const RRP_REASON = 'Synthetic: joins the complaints desk of the office.';

/** @param  list<string>  $roles */
function rrpStaff(string $email, array $roles, string $status = 'active'): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-rrp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    if ($status === 'disabled') {
        $user->status = 'disabled';
        $user->disabled_at = now();
    }
    $user->save();

    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
    }

    return $user->refresh();
}

function rrpCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

function rrpWrongCode(StaffUser $user): string
{
    return rrpCode($user) === '000000' ? '111111' : '000000';
}

/** @return list<string> the titles of every notification sent so far */
function rrpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function rrpOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<array<string, mixed>> every role request, oldest first, then by role */
function rrpRequests(): array
{
    return rrpOwner(fn (): array => array_map(fn (object $r): array => (array) $r, DB::select(
        'SELECT id, staff_user_id, role, scope_kind, scope_id, scope_locale, reason, requested_by, decision, decided_by, decision_reason, assignment_id
         FROM access.role_requests ORDER BY requested_at, role',
    )));
}

/** @return list<string> "role scope_kind" of $staffId's roles in force */
function rrpRoles(string $staffId): array
{
    return rrpOwner(fn (): array => array_map(fn (object $r): string => $r->role.' '.$r->scope_kind, DB::select(
        'SELECT role, scope_kind FROM access.role_assignments WHERE staff_user_id = ? AND now() <@ tstzrange(valid_from, valid_to) ORDER BY role',
        [$staffId],
    )));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rrp');
    $this->approver = $this->staff('Approver Rrp');
    $this->admin = rrpStaff('admin.rrp@gms.invalid', ['administrator']);
    $this->second = rrpStaff('second.rrp@gms.invalid', ['administrator']);
    $this->head = rrpStaff('head.rrp@gms.invalid', ['grievance_office_head']);
    $this->clerk = rrpStaff('clerk.rrp@gms.invalid', []);
    $this->gone = rrpStaff('gone.rrp@gms.invalid', [], 'disabled');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RRP', 'Synthetic office Rrp') RETURNING id");
    $this->unit = (string) DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'UNIT-RRP', 'Synthetic unit Rrp') RETURNING id", [$this->office]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets only administrators open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return RoleRequestsPage::canAccess();
    })->call($this);

    expect([$who($this->admin), $who($this->head), $who($this->clerk)])->toBe([true, false, false]);
});

it('serves the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/role-requests')->assertOk()
        ->assertSee('Role requests')
        ->assertSee('No role has been requested yet.');
});

it('refuses the page over HTTP to the Grievance Office head', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->head)->get('/admin/role-requests')->assertForbidden();
});

it('records a request with a reason and a code, and lists it pending with the office by name', function () {
    $this->actingAs($this->admin);
    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->clerk->id, 'role' => 'case_officer', 'scope_kind' => 'office', 'scope_id' => $this->office,
            'reason' => RRP_REASON, 'step_up_code' => rrpCode($this->admin),
        ])
        ->assertHasNoActionErrors();
    $requests = rrpRequests();

    expect(rrpNotices())->toBe(['Saved'])
        ->and(count($requests))->toBe(1)
        ->and([$requests[0]['staff_user_id'], $requests[0]['role'], $requests[0]['scope_kind'], $requests[0]['scope_id'], $requests[0]['scope_locale']])
        ->toBe([$this->clerk->id, 'case_officer', 'office', $this->office, null])
        ->and([$requests[0]['reason'], $requests[0]['requested_by'], $requests[0]['decision']])->toBe([RRP_REASON, $this->admin->id, null])
        ->and(rrpRoles($this->clerk->id))->toBe([]);
    Livewire::test(RoleRequestsPage::class)
        ->assertSee('Staff clerk.rrp@gms.invalid')
        ->assertSee('OFF-RRP · Synthetic office Rrp')
        ->assertSee('Pending')
        ->assertSee('Staff admin.rrp@gms.invalid');
});

it('asks for a language scope and a unit scope with their own pickers', function () {
    $this->actingAs($this->admin);
    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->clerk->id, 'role' => 'translator', 'scope_kind' => 'locale', 'scope_locale' => 'om',
            'reason' => RRP_REASON, 'step_up_code' => rrpCode($this->admin),
        ])
        ->assertHasNoActionErrors();
    $this->actingAs($this->second);
    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->clerk->id, 'role' => 'supervisor', 'scope_kind' => 'unit', 'scope_id' => $this->unit,
            'reason' => RRP_REASON, 'step_up_code' => rrpCode($this->second),
        ])
        ->assertHasNoActionErrors();
    $requests = rrpRequests();

    expect(array_map(fn (array $r): array => [$r['role'], $r['scope_kind'], $r['scope_id'], $r['scope_locale']], $requests))->toBe([
        ['supervisor', 'unit', $this->unit, null],
        ['translator', 'locale', null, 'om'],
    ]);
    Livewire::test(RoleRequestsPage::class)
        ->assertSee('Afaan Oromoo (om)')
        ->assertSee('OFF-RRP / UNIT-RRP · Synthetic unit Rrp');
});

it('offers only the scope kinds of the chosen role, active places, and active people other than oneself', function () {
    $closed = rrpOwner(fn (): string => (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-RRP-X', 'Synthetic closed office', false) RETURNING id"));
    $this->actingAs($this->admin);

    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->clerk->id, 'role' => 'case_officer', 'scope_kind' => 'office', 'scope_id' => $closed,
            'reason' => RRP_REASON, 'step_up_code' => rrpCode($this->admin),
        ])
        ->assertHasActionErrors(['scope_id' => 'in']);

    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->clerk->id, 'role' => 'administrator', 'scope_kind' => 'office', 'scope_id' => $this->office,
            'reason' => RRP_REASON, 'step_up_code' => rrpCode($this->admin),
        ])
        ->assertHasActionErrors(['scope_kind' => 'in']);
    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->admin->id, 'role' => 'auditor', 'scope_kind' => 'region',
            'reason' => RRP_REASON, 'step_up_code' => rrpCode($this->admin),
        ])
        ->assertHasActionErrors(['staff_id' => 'in']);
    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->gone->id, 'role' => 'auditor', 'scope_kind' => 'region',
            'reason' => RRP_REASON, 'step_up_code' => rrpCode($this->admin),
        ])
        ->assertHasActionErrors(['staff_id' => 'in']);
    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->clerk->id, 'role' => 'case_officer', 'scope_kind' => 'office',
            'reason' => 'short', 'step_up_code' => '',
        ])
        ->assertHasActionErrors(['scope_id' => 'required', 'reason' => 'min', 'step_up_code' => 'required']);
    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->clerk->id, 'role' => 'translator', 'scope_kind' => 'locale',
            'reason' => RRP_REASON, 'step_up_code' => rrpCode($this->admin),
        ])
        ->assertHasActionErrors(['scope_locale' => 'required']);

    expect(rrpNotices())->toBe([])
        ->and(rrpRequests())->toBe([]);
});

it('changes nothing on a wrong code', function () {
    $this->actingAs($this->admin);

    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->clerk->id, 'role' => 'auditor', 'scope_kind' => 'region',
            'reason' => RRP_REASON, 'step_up_code' => rrpWrongCode($this->admin),
        ]);

    expect(rrpNotices())->toBe(['That code is not right. Try the newest code.'])
        ->and(rrpRequests())->toBe([]);
});

it('lets a second administrator approve, never the one who asked, and puts the role in force', function () {
    $this->actingAs($this->admin);
    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->clerk->id, 'role' => 'case_officer', 'scope_kind' => 'office', 'scope_id' => $this->office,
            'reason' => RRP_REASON, 'step_up_code' => rrpCode($this->admin),
        ]);
    $id = (string) rrpRequests()[0]['id'];
    Livewire::test(RoleRequestsPage::class)
        ->assertTableActionHidden('approve', $id)
        ->assertTableActionHidden('reject', $id);

    $this->actingAs($this->second);
    Livewire::test(RoleRequestsPage::class)
        ->assertTableActionVisible('reject', $id)
        ->callTableAction('approve', $id, ['step_up_code' => rrpCode($this->second)])
        ->assertHasNoTableActionErrors();
    Livewire::test(RoleRequestsPage::class)
        ->assertTableActionHidden('approve', $id)
        ->assertSee('Approved');
    $request = rrpRequests()[0];

    expect(rrpNotices())->toBe(['Saved', 'Saved'])
        ->and([$request['decision'], $request['decided_by'], $request['decision_reason']])->toBe(['approved', $this->second->id, null])
        ->and($request['assignment_id'])->not->toBeNull()
        ->and(rrpRoles($this->clerk->id))->toBe(['case_officer office']);
});

it('never lets an administrator decide a request for their own account', function () {
    $this->actingAs($this->admin);
    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->second->id, 'role' => 'auditor', 'scope_kind' => 'region',
            'reason' => RRP_REASON, 'step_up_code' => rrpCode($this->admin),
        ]);
    $id = (string) rrpRequests()[0]['id'];

    $this->actingAs($this->second);
    Livewire::test(RoleRequestsPage::class)
        ->assertTableActionHidden('approve', $id)
        ->assertTableActionHidden('reject', $id);

    $third = rrpOwner(fn (): StaffUser => rrpStaff('third.rrp@gms.invalid', ['administrator']));
    $this->actingAs($third);
    Livewire::test(RoleRequestsPage::class)
        ->callTableAction('approve', $id, ['note' => 'Synthetic: checked with the office.', 'step_up_code' => rrpCode($third)])
        ->assertHasNoTableActionErrors();

    expect(rrpRequests()[0]['decision_reason'])->toBe('Synthetic: checked with the office.')
        ->and(rrpRoles($this->second->id))->toBe(['administrator region', 'auditor region']);
});

it('rejects only with a reason, and shows the database refusing a request decided meanwhile', function () {
    $this->actingAs($this->admin);
    Livewire::test(RoleRequestsPage::class)
        ->callAction('requestRole', data: [
            'staff_id' => $this->clerk->id, 'role' => 'auditor', 'scope_kind' => 'region',
            'reason' => RRP_REASON, 'step_up_code' => rrpCode($this->admin),
        ]);
    $id = (string) rrpRequests()[0]['id'];
    $this->actingAs($this->second);

    Livewire::test(RoleRequestsPage::class)
        ->callTableAction('reject', $id, ['reason' => '', 'step_up_code' => ''])
        ->assertHasTableActionErrors(['reason' => 'required', 'step_up_code' => 'required']);
    $stale = Livewire::test(RoleRequestsPage::class)->mountTableAction('approve', $id);
    Livewire::test(RoleRequestsPage::class)
        ->callTableAction('reject', $id, ['reason' => 'Synthetic: the office has no opening.', 'step_up_code' => rrpCode($this->second)])
        ->assertHasNoTableActionErrors();
    Livewire::test(RoleRequestsPage::class)->assertSee('Rejected');
    $request = rrpRequests()[0];

    expect([$request['decision'], $request['decided_by'], $request['decision_reason'], $request['assignment_id']])
        ->toBe(['rejected', $this->second->id, 'Synthetic: the office has no opening.', null])
        ->and(rrpRoles($this->clerk->id))->toBe([])
        ->and(rrpNotices())->toBe(['Saved', 'Saved']);

    $stale->setTableActionData(['step_up_code' => rrpCode($this->second)])->callMountedTableAction();
    expect(rrpRequests()[0]['decision'])->toBe('rejected')
        ->and(rrpRoles($this->clerk->id))->toBe([]);
});

it('reads every account with its roles in force, without secrets, and the role catalogue', function () {
    rrpOwner(fn () => DB::update(
        "UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?",
        [$this->head->id],
    ));
    $accounts = app(StaffAccounts::class)->list($this->admin);
    $byEmail = array_column($accounts, null, 'email');
    $admin = $byEmail['admin.rrp@gms.invalid'];

    expect(array_keys($admin))->toBe(['id', 'name', 'email', 'status', 'mfa', 'locked', 'roles'])
        ->and([$admin['id'], $admin['status'], $admin['mfa'], $admin['locked']])->toBe([$this->admin->id, 'active', true, false])
        ->and(array_map(fn (array $r): array => [$r['role'], $r['scope_kind'], $r['scope_id'], $r['scope_locale']], $admin['roles']))
        ->toBe([['administrator', 'region', null, null]])
        ->and($byEmail['head.rrp@gms.invalid']['roles'])->toBe([])
        ->and($byEmail['gone.rrp@gms.invalid']['status'])->toBe('disabled')
        ->and(array_column($accounts, 'name'))->toBe(collect($accounts)->pluck('name')->sort()->values()->all())
        ->and(app(StaffAccounts::class)->catalogue($this->admin))->toMatchArray([
            'administrator' => ['region'],
            'case_officer' => ['office', 'unit'],
            'translator' => ['locale'],
            'independent_queue_handler' => ['independent_queue'],
        ]);
});
