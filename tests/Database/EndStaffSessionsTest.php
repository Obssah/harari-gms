<?php

use App\Actions\Access\EndStaffSessions;
use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Support\Facades\DB;

/*
| An administrator signs another staff member out everywhere (ASVS V7.4.5;
| issue #836; Q234). Synthetic staff only.
*/

/** A member of staff, an administrator of the region when $admin. */
function essStaff(string $name, bool $admin = false): StaffUser
{
    $id = test()->staff($name);
    if ($admin) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from)
             VALUES (?, 'administrator', 'region', ?, ?, now() - interval '1 day')",
            [$id, test()->granter, test()->approver],
        );
        DB::select('SELECT access.refresh_staff_scopes(?)', [$id]);
    }

    return StaffUser::query()->findOrFail($id);
}

function essStepUp(StaffUser $user, string $action = EndStaffSessions::STEP_UP_ACTION): void
{
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$user->id]);
    DB::select('SELECT access.record_step_up(?, NULL)', [$action]);
    DB::select("SELECT set_config('app.staff_id', '', true)");
}

/** Ends $staffId's sessions as $by on the staff site's role, without a step-up of its own. */
function essEnd(StaffUser $by, string $staffId): void
{
    DB::statement('SET ROLE gms_staff');
    try {
        app(EndStaffSessions::class)->handle($by, $staffId, new ArraySessionHandler(120), '192.0.2.98');
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** What $callback throws, or null. */
function essThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

function essValidAfter(string $staffId): string
{
    return (string) DB::scalar('SELECT sessions_valid_after::text FROM access.staff_users WHERE id = ?', [$staffId]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ess');
    $this->approver = $this->staff('Approver Ess');
    $this->admin = essStaff('Admin Ess', true);
    $this->officer = essStaff('Officer Ess');
    $this->bystander = essStaff('Bystander Ess');
});

it('ends every session of another person, spends the step-up and records who did it', function () {
    $before = essValidAfter($this->officer->id);
    $bystander = essValidAfter($this->bystander->id);
    $roles = DB::scalar('SELECT count(*) FROM access.role_assignments WHERE staff_user_id = ?', [$this->officer->id]);

    essStepUp($this->admin);
    essEnd($this->admin, $this->officer->id);

    $user = DB::selectOne(
        'SELECT status, sessions_valid_after > ?::timestamptz AS moved FROM access.staff_users WHERE id = ?',
        [$before, $this->officer->id],
    );
    $grant = DB::selectOne("SELECT id, used_at IS NOT NULL AS used FROM access.step_up_grants WHERE action = 'access.staff_sessions_end'");
    $event = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, case_id, subject, source_ip::text AS ip, data FROM audit.events WHERE action = 'access.staff_sessions_ended'");

    expect($user)->toEqual((object) ['status' => 'active', 'moved' => true])
        ->and(essValidAfter($this->bystander->id))->toBe($bystander)
        ->and(DB::scalar('SELECT count(*) FROM access.role_assignments WHERE staff_user_id = ?', [$this->officer->id]))->toBe($roles)
        ->and($grant->used)->toBeTrue()
        ->and($event->actor_kind)->toBe('staff')
        ->and($event->actor_ref)->toBe($this->admin->id)
        ->and($event->actor_role)->toBe('administrator')
        ->and($event->case_id)->toBeNull()
        ->and($event->subject)->toBe('access.staff_users:'.$this->officer->id)
        ->and($event->ip)->toBe('192.0.2.98/32')
        ->and(json_decode($event->data, true, 512, JSON_THROW_ON_ERROR))->toBe(['step_up_grant_id' => $grant->id]);
});

it('needs a fresh step-up for each sign-out', function () {
    essStepUp($this->admin);
    essEnd($this->admin, $this->officer->id);

    $again = essThrown(fn () => essEnd($this->admin, $this->bystander->id));

    expect($again)->toBeInstanceOf(StepUpRequired::class)
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'access.staff_sessions_ended'"))->toBe(1);
});

it('refuses what an administrator may not do', function (Closure $call, string $class, string $message) {
    $before = essValidAfter($this->officer->id);
    $own = essValidAfter($this->admin->id);

    $thrown = essThrown(fn () => $call->call($this));

    expect($thrown)->toBeInstanceOf($class)
        ->and($thrown?->getMessage())->toBe($message)
        ->and(essValidAfter($this->officer->id))->toBe($before)
        ->and(essValidAfter($this->admin->id))->toBe($own)
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'access.staff_sessions_ended'"))->toBe(0);
})->with([
    'not an administrator' => [function () {
        essStepUp($this->bystander);
        essEnd($this->bystander, $this->officer->id);
    }, RoleChangeRefused::class, 'Only an administrator ends another person\'s sessions.'],
    'their own account' => [function () {
        essStepUp($this->admin);
        essEnd($this->admin, $this->admin->id);
    }, RoleChangeRefused::class, 'Your own other sessions end from My sessions.'],
    'no such account' => [function () {
        essStepUp($this->admin);
        essEnd($this->admin, '019b0000-0000-7000-8000-000000000000');
    }, RoleChangeNotFound::class, 'No such staff account.'],
    'not an id' => [function () {
        essStepUp($this->admin);
        essEnd($this->admin, 'not-a-uuid');
    }, RoleChangeNotFound::class, 'No such staff account.'],
    'a disabled account' => [function () {
        DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->bystander->id]);
        essStepUp($this->admin);
        essEnd($this->admin, $this->bystander->id);
    }, RoleChangeNotAllowed::class, 'This account is disabled; its sessions have already ended.'],
    'no step-up' => [fn () => essEnd($this->admin, $this->officer->id), StepUpRequired::class, 'A fresh authenticator code is needed for access.staff_sessions_end.'],
    'a step-up for another action' => [function () {
        essStepUp($this->admin, 'access.staff_disable');
        essEnd($this->admin, $this->officer->id);
    }, StepUpRequired::class, 'A fresh authenticator code is needed for access.staff_sessions_end.'],
]);

it('keeps the function from the public and the citizen site', function () {
    $can = fn (string $role): bool => (bool) DB::scalar("SELECT has_function_privilege(?, 'access.end_staff_sessions(uuid, inet)', 'EXECUTE')", [$role]);

    expect($can('public'))->toBeFalse()
        ->and($can('gms_citizen'))->toBeFalse()
        ->and($can('gms_worker'))->toBeFalse()
        ->and($can('gms_staff'))->toBeTrue();
});
