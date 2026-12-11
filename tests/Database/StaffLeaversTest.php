<?php

use App\Actions\Access\DisableStaff;
use App\Actions\Cases\HandOverCase;
use App\Actions\Cases\ListCasesWithoutOfficer;
use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Leavers and the cases they leave (D12; issue #297; Q109). Synthetic
| staff, offices, cases and reasons only.
*/

const LVR_REASON = 'Synthetic: leaves the regional service.';

/** A member of staff with $role since yesterday, scoped to 'office', 'other', the region or the independent queue. */
function lvrStaff(string $name, ?string $role = null, string $scope = 'office'): StaffUser
{
    $id = test()->staff($name);
    if ($role !== null) {
        lvrGrant($id, $role, $scope);
    }

    return StaffUser::query()->findOrFail($id);
}

/** A role from yesterday (or from $from) until $to, with the case scopes it gives. */
function lvrGrant(string $staffId, string $role, string $scope = 'office', string $from = '-1 day', ?string $to = null): string
{
    $office = match ($scope) {
        'office' => test()->office,
        'other' => test()->otherOffice,
        default => null,
    };
    $id = (string) DB::scalar(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from, valid_to)
         VALUES (?, ?, ?, ?, ?, ?, now() + ?::interval, now() + ?::interval) RETURNING id',
        [$staffId, $role, $office === null ? $scope : 'office', $office, test()->granter, test()->approver, $from, $to],
    );
    DB::select('SELECT access.refresh_staff_scopes(?)', [$staffId]);

    return $id;
}

/** A case of $office, routed there and accepted by $officer (T3, T5), as the state machine would. */
function lvrCase(string $reference, StaffUser $officer, ?string $office = null, string $sensitivity = 'normal'): string
{
    $case = test()->case($reference, $office ?? test()->office, $sensitivity);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'assigned', state_changed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$officer->id]);
    DB::update("UPDATE cases.cases SET state = 'investigation', state_changed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.staff_id', '', true)");
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $case;
}

function lvrStepUp(StaffUser $user, string $action = DisableStaff::STEP_UP_ACTION): void
{
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$user->id]);
    DB::select('SELECT access.record_step_up(?, NULL)', [$action]);
    DB::select("SELECT set_config('app.staff_id', '', true)");
}

/**
 * Runs $callback as gms_staff, as the staff site does, keeping what it writes.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function lvrAsStaff(Closure $callback): mixed
{
    DB::statement('SET ROLE gms_staff');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function lvrDisable(StaffUser $by, string $staffId, string $reason = LVR_REASON): int
{
    lvrStepUp($by);

    return lvrAsStaff(fn (): int => app(DisableStaff::class)->handle($by, $staffId, $reason, '192.0.2.97'));
}

/** @return list<array<string, mixed>> */
function lvrList(StaffUser $user): array
{
    return lvrAsStaff(fn (): array => app(ListCasesWithoutOfficer::class)->handle($user));
}

/** @return array<string, string> reference => why */
function lvrWhy(StaffUser $user): array
{
    return array_column(lvrList($user), 'why', 'reference');
}

/** What $callback throws, or null. */
function lvrThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Lvr');
    $this->approver = $this->staff('Approver Lvr');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-LVR-A', 'Synthetic office A') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-LVR-B', 'Synthetic office B') RETURNING id");
    $this->admin = lvrStaff('Admin Lvr', 'administrator', 'region');
    $this->otherAdmin = lvrStaff('Other Admin Lvr', 'administrator', 'region');
    $this->leaver = lvrStaff('Leaver Lvr', 'case_officer');
    $this->colleague = lvrStaff('Colleague Lvr', 'case_officer');
    $this->supervisor = lvrStaff('Supervisor Lvr', 'supervisor');
    $this->case = lvrCase('HR-2026-LVR01', $this->leaver);
});

it('disables a leaver, ends every role in force and keeps their cases for a supervisor', function () {
    lvrGrant($this->leaver->id, 'translator', 'region');
    $tomorrow = lvrGrant($this->leaver->id, 'supervisor', 'office', '1 day');
    lvrCase('HR-2026-LVR02', $this->leaver);
    $closed = lvrCase('HR-2026-LVR03', $this->leaver);
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ?', [$closed]);
    $before = DB::scalar('SELECT sessions_valid_after FROM access.staff_users WHERE id = ?', [$this->leaver->id]);

    $left = lvrDisable($this->admin, $this->leaver->id, '  '.LVR_REASON.'  ');

    $user = DB::selectOne('SELECT status, disabled_at IS NOT NULL AS dated, sessions_valid_after > ?::timestamptz AS revoked FROM access.staff_users WHERE id = ?', [$before, $this->leaver->id]);
    $ends = DB::select(
        'SELECT a.role, e.ended_by, e.reason, e.ended_at = a.valid_to AS same, e.step_up_id
         FROM access.role_ends e JOIN access.role_assignments a ON a.id = e.assignment_id
         WHERE a.staff_user_id = ? ORDER BY a.role',
        [$this->leaver->id],
    );
    $event = DB::selectOne("SELECT actor_ref, subject, source_ip::text AS ip, data FROM audit.events WHERE action = 'access.staff_disabled'");
    $data = json_decode($event->data, true);
    $grant = DB::selectOne("SELECT id, used_at IS NOT NULL AS used FROM access.step_up_grants WHERE action = 'access.staff_disable'");

    expect($left)->toBe(2)
        ->and($user)->toEqual((object) ['status' => 'disabled', 'dated' => true, 'revoked' => true])
        ->and(array_column($ends, 'role'))->toBe(['case_officer', 'translator'])
        ->and(array_unique(array_column($ends, 'reason')))->toBe([LVR_REASON])
        ->and(array_unique(array_column($ends, 'ended_by')))->toBe([$this->admin->id])
        ->and(array_unique(array_column($ends, 'same')))->toBe([true])
        ->and(array_unique(array_column($ends, 'step_up_id')))->toBe([$grant->id])
        ->and($grant->used)->toBeTrue()
        ->and(DB::scalar('SELECT valid_to FROM access.role_assignments WHERE id = ?', [$tomorrow]))->toBeNull()
        ->and(DB::scalar('SELECT count(*) FROM access.staff_scopes WHERE staff_user_id = ?', [$this->leaver->id]))->toBe(0)
        ->and($event->actor_ref)->toBe($this->admin->id)
        ->and($event->subject)->toBe('access.staff_users:'.$this->leaver->id)
        ->and($event->ip)->toBe('192.0.2.97/32')
        ->and(array_column($data['roles_ended'], 'role'))->toBe(['case_officer', 'translator'])
        ->and($data['roles_ended'][0]['scope_id'])->toBe($this->office)
        ->and($data['open_cases_left'])->toBe(2)
        ->and($data['step_up_grant_id'])->toBe($grant->id)
        ->and(DB::scalar('SELECT officer_id FROM cases.assignments WHERE case_id = ? AND ended_at IS NULL', [$this->case]))->toBe($this->leaver->id)
        ->and(lvrList($this->supervisor))->toHaveCount(2)
        ->and(lvrList($this->supervisor)[0])->toMatchArray([
            'case_id' => $this->case,
            'reference' => 'HR-2026-LVR01',
            'lead_office_id' => $this->office,
            'office_name' => 'Synthetic office A',
            'state' => 'investigation',
            'officer_id' => $this->leaver->id,
            'officer_name' => 'Leaver Lvr',
            'why' => 'account_disabled',
        ]);
});

it('leaves other people\'s roles alone', function () {
    $roles = fn (): array => array_column(DB::select('SELECT id, valid_to FROM access.role_assignments WHERE staff_user_id <> ? ORDER BY id', [$this->leaver->id]), 'valid_to', 'id');
    $before = $roles();

    lvrDisable($this->admin, $this->leaver->id);

    expect($roles())->toBe($before)
        ->and(DB::scalar('SELECT count(*) FROM access.role_ends'))->toBe(1)
        ->and(DB::scalar("SELECT count(*) FROM access.staff_users WHERE status = 'disabled'"))->toBe(1);
});

it('drops a case from the list once the supervisor hands it on', function () {
    lvrDisable($this->admin, $this->leaver->id);
    $before = lvrWhy($this->supervisor);

    lvrAsStaff(fn () => app(HandOverCase::class)->handle($this->supervisor, $this->case, $this->colleague->id, 'The officer has left the service.', '192.0.2.98'));

    expect($before)->toBe(['HR-2026-LVR01' => 'account_disabled'])
        ->and(lvrWhy($this->supervisor))->toBe([]);
});

it('lists a case whose officer lost the role or moved, and says why', function () {
    $moved = lvrStaff('Mover Lvr');
    $role = lvrGrant($moved->id, 'case_officer', 'office', '-2 days');
    $movedCase = lvrCase('HR-2026-LVR04', $moved);
    DB::update("UPDATE access.role_assignments SET valid_to = now() - interval '1 hour' WHERE id = ?", [$role]);
    lvrGrant($moved->id, 'case_officer', 'other');

    $roleless = lvrStaff('Roleless Lvr', 'translator', 'region');
    $gone = lvrGrant($roleless->id, 'case_officer', 'office', '-2 days');
    $rolelessCase = lvrCase('HR-2026-LVR05', $roleless);
    DB::update("UPDATE access.role_assignments SET valid_to = now() - interval '1 hour' WHERE id = ?", [$gone]);
    DB::select('SELECT access.refresh_staff_scopes(?)', [$roleless->id]);

    $excluded = lvrCase('HR-2026-LVR06', $this->colleague);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'declaration')", [$excluded, $this->colleague->id]);

    expect(lvrWhy($this->supervisor))->toBe([
        'HR-2026-LVR04' => 'out_of_scope',
        'HR-2026-LVR05' => 'no_officer_role',
        'HR-2026-LVR06' => 'out_of_scope',
    ])->and(array_column(lvrList($this->supervisor), 'case_id'))->toBe([$movedCase, $rolelessCase, $excluded]);
});

it('lists only open cases the supervisor sees, with an accepted officer', function () {
    $away = lvrStaff('Away Lvr', 'case_officer', 'other');
    lvrCase('HR-2026-LVR07', $away, $this->otherOffice);
    $closed = lvrCase('HR-2026-LVR08', $this->leaver);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now(), state_changed_at = now() WHERE id = ?", [$closed]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    $routed = $this->case('HR-2026-LVR09', $this->office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'assigned', state_changed_at = now() WHERE id = ?", [$routed]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    $tombstoned = lvrCase('HR-2026-LVR10', $this->leaver);
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$tombstoned]);

    lvrDisable($this->admin, $this->leaver->id);
    lvrDisable($this->admin, $away->id);

    expect(lvrWhy($this->supervisor))->toBe(['HR-2026-LVR01' => 'account_disabled'])
        ->and(DB::scalar("SELECT data->>'open_cases_left' FROM audit.events WHERE action = 'access.staff_disabled' AND subject = ?", ['access.staff_users:'.$this->leaver->id]))->toBe('1')
        ->and(lvrWhy(lvrStaff('Regional Supervisor Lvr', 'supervisor', 'region')))->toBe([
            'HR-2026-LVR01' => 'account_disabled',
            'HR-2026-LVR07' => 'account_disabled',
        ]);
});

it('shows a senior-official case only to the independent queue', function () {
    $handler = lvrStaff('Handler Lvr', 'independent_queue_handler', 'independent_queue');
    $queue = lvrStaff('Queue Lead Lvr', 'independent_queue_handler', 'independent_queue');
    lvrCase('HR-2026-LVR11', $handler, null, 'senior_official');
    lvrCase('HR-2026-LVR12', $queue, null, 'senior_official');

    lvrDisable($this->admin, $handler->id);

    expect(lvrWhy($queue))->toBe(['HR-2026-LVR11' => 'account_disabled'])
        ->and(lvrWhy($this->supervisor))->toBe([]);
});

it('shows the list only to a supervisor or the independent queue', function () {
    lvrDisable($this->admin, $this->leaver->id);

    expect(lvrThrown(fn () => lvrList($this->colleague)))->toBeInstanceOf(TransitionRefused::class)
        ->and(lvrThrown(fn () => lvrList($this->admin)))->toBeInstanceOf(TransitionRefused::class)
        ->and(lvrThrown(fn () => lvrList($this->leaver)))->toBeInstanceOf(TransitionRefused::class)
        ->and(lvrThrown(fn () => lvrList($this->supervisor)))->toBeNull();
});

it('refuses what an administrator may not do', function (Closure $call, string $class, ?string $message = null) {
    $thrown = lvrThrown(fn () => $call->call($this));

    expect($thrown)->toBeInstanceOf($class)
        ->and(DB::scalar("SELECT count(*) FROM access.staff_users WHERE status = 'disabled'"))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM access.role_ends'))->toBe(0);
    if ($message !== null) {
        expect($thrown->getMessage())->toBe($message);
    }
})->with([
    'not an administrator' => [fn () => lvrDisable($this->supervisor, $this->leaver->id), RoleChangeRefused::class, 'Only an administrator disables a staff account.'],
    'their own account' => [fn () => lvrDisable($this->admin, $this->admin->id), RoleChangeRefused::class, 'An administrator cannot disable their own account.'],
    'a short reason' => [fn () => lvrDisable($this->admin, $this->leaver->id, '  Too short  '), InvalidArgumentException::class, 'Disabling an account needs a reason of 10 to 2000 characters.'],
    'a long reason' => [fn () => lvrDisable($this->admin, $this->leaver->id, str_repeat('x', 2001)), InvalidArgumentException::class],
    'no such account' => [fn () => lvrDisable($this->admin, '019b0000-0000-7000-8000-000000000000'), RoleChangeNotFound::class, 'No such staff account.'],
    'not an id' => [fn () => lvrDisable($this->admin, 'not-a-uuid'), RoleChangeNotFound::class],
    'no step-up' => [fn () => lvrAsStaff(fn () => app(DisableStaff::class)->handle($this->admin, $this->leaver->id, LVR_REASON)), StepUpRequired::class],
    'a step-up for another action' => [function () {
        lvrStepUp($this->admin, 'access.role_end');

        return lvrAsStaff(fn () => app(DisableStaff::class)->handle($this->admin, $this->leaver->id, LVR_REASON));
    }, StepUpRequired::class],
]);

it('takes exactly 10 and 2000 characters, and refuses an account already disabled', function () {
    lvrDisable($this->admin, $this->leaver->id, '0123456789');
    lvrDisable($this->admin, $this->colleague->id, str_repeat('y', 2000));

    $again = lvrThrown(fn () => lvrDisable($this->otherAdmin, $this->leaver->id));

    expect($again)->toBeInstanceOf(RoleChangeNotAllowed::class)
        ->and($again?->getMessage())->toBe('This account is already disabled.')
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'access.staff_disabled'"))->toBe(2);
});

it('refuses a call with no reason', function () {
    lvrStepUp($this->admin);
    $code = '';
    try {
        DB::transaction(function () {
            DB::select("SELECT set_config('app.staff_id', ?, true)", [$this->admin->id]);
            DB::select('SELECT access.disable_staff(?::uuid, NULL, NULL)', [$this->leaver->id]);
        });
    } catch (QueryException $e) {
        $code = (string) $e->getCode();
    }

    expect($code)->toBe('22023');
});

it('keeps the functions from the public and the helper from staff', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar('SELECT has_function_privilege(?, ?, \'EXECUTE\')', [$role, $function]);

    expect($can('public', 'cases.officer_cannot_act(cases.cases, uuid)'))->toBeFalse()
        ->and($can('gms_staff', 'cases.officer_cannot_act(cases.cases, uuid)'))->toBeFalse()
        ->and($can('gms_citizen', 'access.disable_staff(uuid, text, inet)'))->toBeFalse()
        ->and($can('gms_citizen', 'cases.cases_without_officer()'))->toBeFalse()
        ->and($can('gms_staff', 'access.disable_staff(uuid, text, inet)'))->toBeTrue()
        ->and($can('gms_staff', 'cases.cases_without_officer()'))->toBeTrue();
});
