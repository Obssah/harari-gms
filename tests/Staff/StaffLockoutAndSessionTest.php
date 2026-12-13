<?php

use App\Actions\Access\UnlockStaffAccount;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Filament\Auth\Login;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| Lockout, session limits and the sign-in audit trail (ADR-0023; threat
| model TM-4.1, TM-4.4; issue #47). As in StaffSignInTest, fixtures are
| written by the test superuser and the site runs as gms_staff.
| Synthetic people only.
*/

const GUARD_PASSWORD = 'synthetic-password-2';
// The test client's address; production sees the staff VPN address.
const GUARD_IP = '127.0.0.1';

function guardStaff(string $email, ?string $secret): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = GUARD_PASSWORD;
    $user->app_authentication_secret_enc = $secret;
    $user->mfa_confirmed_at = $secret === null ? null : now();
    $user->save();

    return $user->refresh();
}

/** Run $callback as the test superuser, then go back to the role before. */
function guardAsSuperuser(Closure $callback): mixed
{
    $role = (string) DB::scalar('SELECT current_user');
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE '.$role);
    }
}

/**
 * The audit events about $staffId, oldest first.
 *
 * @return list<array{action: string, data: array<string, mixed>, source_ip: string|null}>
 */
function guardEvents(string $staffId): array
{
    return guardAsSuperuser(fn () => array_map(fn (object $row): array => [
        'action' => $row->action,
        'data' => json_decode($row->data, true),
        'source_ip' => $row->source_ip,
    ], DB::select(
        "SELECT action, data::text AS data, host(source_ip) AS source_ip FROM audit.events WHERE actor_ref = ? OR subject = 'access.staff_users:' || ? ORDER BY id",
        [$staffId, $staffId],
    )));
}

function guardRow(string $staffId): object
{
    return guardAsSuperuser(fn () => DB::selectOne(
        'SELECT failed_sign_ins, locked_at, sessions_valid_after FROM access.staff_users WHERE id = ?',
        [$staffId],
    ));
}

function guardPassword(string $email, string $password = GUARD_PASSWORD)
{
    // Filament's per-IP limit (5 a minute) is not what these tests are about.
    Cache::flush();

    return Livewire::test(Login::class)
        ->fillForm(['email' => $email, 'password' => $password])
        ->call('authenticate');
}

function guardAdministrator(string $email): StaffUser
{
    $admin = guardStaff($email, null);
    guardAsSuperuser(function () use ($admin) {
        $granter = DB::scalar("INSERT INTO access.staff_users (name, email) VALUES ('Granter', ?) RETURNING id", ['granter.'.$admin->email]);
        $approver = DB::scalar("INSERT INTO access.staff_users (name, email) VALUES ('Approver', ?) RETURNING id", ['approver.'.$admin->email]);
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'administrator', 'region', ?, ?)",
            [$admin->id, $granter, $approver],
        );
    });

    return $admin->refresh();
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    $this->secret = (new Google2FA)->generateSecretKey();
});

it('audits a wrong password for a known account, with the staff IP, and stores nothing for an unknown one', function () {
    $user = guardStaff('lock1@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');

    guardPassword('lock1@gms.invalid', 'wrong-password')->assertHasFormErrors(['email']);
    guardPassword('nobody@gms.invalid', 'wrong-password')->assertHasFormErrors(['email']);

    expect(guardEvents($user->id))->toBe([
        ['action' => 'auth.sign_in_failed', 'data' => ['factor' => 'password'], 'source_ip' => GUARD_IP],
    ])
        ->and(guardRow($user->id)->failed_sign_ins)->toBe(1)
        ->and(guardAsSuperuser(fn () => DB::scalar('SELECT count(*) FROM audit.events')))->toBe(1);
});

it('locks the account at the tenth failure, and then refuses even the right password', function () {
    $user = guardStaff('lock2@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');

    foreach (range(1, 10) as $ignored) {
        guardPassword('lock2@gms.invalid', 'wrong-password');
    }

    $row = guardRow($user->id);
    expect($row->locked_at)->not->toBeNull()
        ->and($row->sessions_valid_after >= $row->locked_at)->toBeTrue();

    guardPassword('lock2@gms.invalid')->assertHasFormErrors(['email']);
    $this->assertGuest();

    $events = guardEvents($user->id);
    expect(array_count_values(array_column($events, 'action')))->toBe(['auth.sign_in_failed' => 11, 'auth.account_locked' => 1])
        ->and($events[10])->toBe(['action' => 'auth.account_locked', 'data' => ['failures' => 10], 'source_ip' => GUARD_IP])
        ->and($events[11])->toBe(['action' => 'auth.sign_in_failed', 'data' => ['factor' => 'locked'], 'source_ip' => GUARD_IP]);
});

it('lets an address try a password 5 times a minute, then refuses even the right one without counting it (#747)', function () {
    $user = guardStaff('lock9@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');
    Cache::flush();
    $try = fn (string $password) => Livewire::test(Login::class)
        ->fillForm(['email' => 'lock9@gms.invalid', 'password' => $password])
        ->call('authenticate');

    foreach (range(1, 5) as $ignored) {
        $try('wrong-password')->assertHasFormErrors(['email']);
    }

    $try(GUARD_PASSWORD)->assertHasNoFormErrors()->assertNotified()->assertSet('userUndertakingMultiFactorAuthentication', null);
    $this->assertGuest();
    expect(guardRow($user->id)->failed_sign_ins)->toBe(5)
        ->and(guardEvents($user->id))->toHaveCount(5);

    $this->travel(61)->seconds();

    $try(GUARD_PASSWORD)->assertHasNoFormErrors()->assertNotSet('userUndertakingMultiFactorAuthentication', null);
    expect(guardEvents($user->id))->toHaveCount(5);
});

it('counts a wrong TOTP code, and a completed sign-in resets the count and is audited', function () {
    $user = guardStaff('lock3@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');

    $login = guardPassword('lock3@gms.invalid');
    $login->set('data.multiFactor.app.code', '000000')->call('authenticate');
    $this->assertGuest();
    expect(guardRow($user->id)->failed_sign_ins)->toBe(1);

    $login->set('data.multiFactor.app.code', (new Google2FA)->getCurrentOtp($this->secret))->call('authenticate');
    $this->assertAuthenticated();

    expect(guardRow($user->id)->failed_sign_ins)->toBe(0)
        ->and(guardEvents($user->id))->toBe([
            ['action' => 'auth.sign_in_failed', 'data' => ['factor' => 'totp'], 'source_ip' => GUARD_IP],
            ['action' => 'auth.signed_in', 'data' => ['factor' => 'totp'], 'source_ip' => GUARD_IP],
        ])
        ->and(StaffSession::endReason(session()->driver(), $user->refresh()))->toBeNull();
});

it('gives staff no way to change their own lock, count or session cut-off', function (string $sql) {
    $user = guardStaff('lock4@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');

    $denied = DB::transaction(function () use ($user, $sql) {
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$user->id]);

        return $this->isDenied(fn () => DB::update($sql, [$user->id]));
    });

    expect($denied)->toBeTrue();
})->with([
    'unlock' => ['UPDATE access.staff_users SET locked_at = NULL WHERE id = ?'],
    'reset the count' => ['UPDATE access.staff_users SET failed_sign_ins = 0 WHERE id = ?'],
    'keep old sessions' => ["UPDATE access.staff_users SET sessions_valid_after = now() - interval '1 day' WHERE id = ?"],
]);

it('does not unlock through a successful-sign-in reset', function () {
    $user = guardStaff('lock5@gms.invalid', $this->secret);
    guardAsSuperuser(fn () => DB::update('UPDATE access.staff_users SET failed_sign_ins = 10, locked_at = now() WHERE id = ?', [$user->id]));
    DB::statement('SET ROLE gms_staff');

    DB::transaction(function () use ($user) {
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$user->id]);
        DB::select('SELECT access.sign_in_succeeded()');
    });

    expect(guardRow($user->id)->failed_sign_ins)->toBe(10)
        ->and(guardRow($user->id)->locked_at)->not->toBeNull();
});

it('lets another administrator unlock an account, and audits it', function () {
    $user = guardStaff('lock6@gms.invalid', $this->secret);
    $admin = guardAdministrator('admin6@gms.invalid');
    guardAsSuperuser(fn () => DB::update('UPDATE access.staff_users SET failed_sign_ins = 10, locked_at = now() WHERE id = ?', [$user->id]));
    DB::statement('SET ROLE gms_staff');

    app(UnlockStaffAccount::class)->handle($admin, $user->id);

    expect(guardRow($user->id)->locked_at)->toBeNull()
        ->and(guardRow($user->id)->failed_sign_ins)->toBe(0)
        ->and(array_column(guardEvents($user->id), 'action'))->toBe(['access.account_unlocked']);
});

it('refuses an unlock by the person themselves or by someone who is not an administrator', function () {
    $admin = guardAdministrator('admin7@gms.invalid');
    $other = guardStaff('lock7@gms.invalid', $this->secret);
    guardAsSuperuser(fn () => DB::update('UPDATE access.staff_users SET locked_at = now() WHERE id IN (?, ?)', [$admin->id, $other->id]));
    DB::statement('SET ROLE gms_staff');

    expect(fn () => app(UnlockStaffAccount::class)->handle($admin->refresh(), $admin->id))
        ->toThrow(RoleChangeRefused::class, 'Only another administrator can unlock a staff account.')
        ->and(fn () => app(UnlockStaffAccount::class)->handle($other->refresh(), $admin->id))
        ->toThrow(RoleChangeRefused::class, 'Only another administrator can unlock a staff account.')
        ->and(guardRow($admin->id)->locked_at)->not->toBeNull();
});

it('says when the account to unlock is not locked, or does not exist', function () {
    $admin = guardAdministrator('admin8@gms.invalid');
    $other = guardStaff('lock8@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');

    expect(fn () => app(UnlockStaffAccount::class)->handle($admin, $other->id))
        ->toThrow(RoleChangeNotFound::class, 'That account is not locked.')
        ->and(fn () => app(UnlockStaffAccount::class)->handle($admin, 'not-a-uuid'))
        ->toThrow(RoleChangeNotFound::class, 'That account is not locked.')
        ->and(array_column(guardEvents($other->id), 'action'))->toBe([]);
});

it('keeps an active session going and ends it after 15 idle minutes', function () {
    $user = guardStaff('sess1@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');
    StaffSession::start(session()->driver());

    $this->actingAs($user)->get('/')->assertOk();

    Date::setTestNow(now()->addMinutes(14));
    $this->get('/')->assertOk();

    Date::setTestNow(now()->addMinutes(16));
    $this->get('/')->assertRedirect('/login');
    $this->assertGuest();

    expect(guardEvents($user->id))->toBe([
        ['action' => 'auth.session_ended', 'data' => ['reason' => 'idle'], 'source_ip' => null],
    ]);
});

it('ends a session after 10 hours however active it is', function () {
    $user = guardStaff('sess2@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');
    StaffSession::start(session()->driver());
    $this->actingAs($user);

    foreach (range(1, 42) as $ignored) {
        Date::setTestNow(now()->addMinutes(14));
        $this->get('/')->assertOk();
    }

    Date::setTestNow(now()->addMinutes(14));
    $this->get('/')->assertRedirect('/login');

    expect(array_column(guardEvents($user->id), 'data'))->toBe([['reason' => 'absolute']]);
});

it('ends a session at once when a role changes, or the account is locked or disabled', function (Closure $change) {
    $user = guardStaff('sess3@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');
    StaffSession::start(session()->driver());

    $this->actingAs($user)->get('/')->assertOk();

    guardAsSuperuser(fn () => $change($user->id));

    $this->actingAs($user->refresh())->get('/')->assertRedirect('/login');

    expect(array_column(guardEvents($user->id), 'data'))->toBe([['reason' => 'revoked']]);
})->with([
    'role granted' => [function (string $id) {
        $granter = DB::scalar("INSERT INTO access.staff_users (name, email) VALUES ('G', 'g.sess3@gms.invalid') RETURNING id");
        $approver = DB::scalar("INSERT INTO access.staff_users (name, email) VALUES ('A', 'a.sess3@gms.invalid') RETURNING id");
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'case_officer', 'region', ?, ?)",
            [$id, $granter, $approver],
        );
    }],
    'locked' => [fn (string $id) => DB::update('UPDATE access.staff_users SET locked_at = now() WHERE id = ?', [$id])],
    'disabled' => [fn (string $id) => DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$id])],
]);

it('ends a session that the sign-in page did not start', function () {
    $user = guardStaff('sess4@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');

    $this->actingAs($user)->get('/')->assertRedirect('/login');

    expect(array_column(guardEvents($user->id), 'data'))->toBe([['reason' => 'not_started']]);
});
