<?php

use App\Filament\Auth\Login;
use App\Models\MfaRecoveryCode;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| Staff sign-in (ADR-0023, port-list.md part 6, data-model.md §5.2).
| Fixtures are written as the test superuser; everything the staff site does
| runs as gms_staff (SET ROLE inside the test transaction), so these tests
| also prove that the role's grants and row-level security are enough, and
| no more than enough. Synthetic people only.
*/

const SIGNIN_PASSWORD = 'synthetic-password-1';

function signinStaff(string $email, ?string $secret = null, array $recoveryCodes = [], string $status = 'active'): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = SIGNIN_PASSWORD;
    $user->app_authentication_secret_enc = $secret;
    $user->mfa_confirmed_at = $secret === null ? null : now();
    $user->status = $status;
    $user->disabled_at = $status === 'disabled' ? now() : null;
    $user->save();

    foreach ($recoveryCodes as $code) {
        MfaRecoveryCode::query()->create(['staff_user_id' => $user->id, 'code_hash' => Hash::make($code)]);
    }

    return $user->refresh();
}

function asStaffRole(): void
{
    DB::statement('SET ROLE gms_staff');
}

function passwordStep(string $email, string $password = SIGNIN_PASSWORD)
{
    return Livewire::test(Login::class)
        ->fillForm(['email' => $email, 'password' => $password])
        ->call('authenticate');
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    $this->secret = (new Google2FA)->generateSecretKey();
});

it('sends a guest to the sign-in page, which has no "remember me"', function () {
    asStaffRole();

    $this->get('/')->assertRedirect('/login');
    Livewire::test(Login::class)->assertFormFieldDoesNotExist('remember');
});

it('refuses a wrong password', function () {
    signinStaff('a@gms.invalid', $this->secret);
    asStaffRole();

    passwordStep('a@gms.invalid', 'wrong-password')->assertHasFormErrors(['email']);
    $this->assertGuest();
});

it('asks for a TOTP code after the password, and signs in only with a valid one', function () {
    signinStaff('a@gms.invalid', $this->secret);
    asStaffRole();

    $login = passwordStep('a@gms.invalid');
    $this->assertGuest();

    $login->set('data.multiFactor.app.code', '000000')->call('authenticate');
    $this->assertGuest();

    $login->set('data.multiFactor.app.code', (new Google2FA)->getCurrentOtp($this->secret))->call('authenticate');
    $this->assertAuthenticated();
});

it('sends a staff member without an authenticator app to set one up before anything else', function () {
    $user = signinStaff('new@gms.invalid');
    asStaffRole();

    passwordStep('new@gms.invalid');
    $this->assertAuthenticatedAs($user);

    $this->get('/')->assertRedirect(route('filament.staff.auth.multi-factor-authentication.set-up-required'));
});

it('refuses a disabled account, even with the right password', function () {
    signinStaff('gone@gms.invalid', $this->secret, status: 'disabled');
    asStaffRole();

    passwordStep('gone@gms.invalid')->assertHasFormErrors(['email']);
    $this->assertGuest();
});

it('accepts a recovery code once, before sign-in, and keeps the used row', function () {
    $user = signinStaff('a@gms.invalid', $this->secret, ['AAAA-BBBB-CCCC', 'DDDD-EEEE-FFFF']);
    asStaffRole();

    passwordStep('a@gms.invalid')
        ->set('data.multiFactor.app.useRecoveryCode', true)
        ->set('data.multiFactor.app.recoveryCode', 'AAAA-BBBB-CCCC')
        ->call('authenticate');
    $this->assertAuthenticatedAs($user);

    expect(MfaRecoveryCode::query()->where('staff_user_id', $user->id)->whereNotNull('used_at')->count())->toBe(1)
        ->and($user->getAppAuthenticationRecoveryCodes())->toHaveCount(1);

    auth()->logout();
    passwordStep('a@gms.invalid')
        ->set('data.multiFactor.app.useRecoveryCode', true)
        ->set('data.multiFactor.app.recoveryCode', 'AAAA-BBBB-CCCC')
        ->call('authenticate');
    $this->assertGuest();
});

it('stores the TOTP secret only as a P2 envelope', function () {
    $user = signinStaff('a@gms.invalid', $this->secret);

    $raw = DB::table('access.staff_users')->where('id', $user->id)->value('app_authentication_secret_enc');

    expect($raw)->toStartWith('p2v1.')->not->toContain($this->secret)
        ->and($user->getAppAuthenticationSecret())->toBe($this->secret)
        ->and(fn () => DB::update("UPDATE access.staff_users SET app_authentication_secret_enc = 'plain' WHERE id = ?", [$user->id]))
        ->toThrow(QueryException::class, 'staff_users_mfa_secret_p2');
});

it('lets the signed-in staff member change only their own credentials', function () {
    $me = signinStaff('me@gms.invalid', $this->secret);
    $other = signinStaff('other@gms.invalid', $this->secret);

    $this->asRole('gms_staff', $me->id, function () use ($me, $other) {
        expect(DB::update('UPDATE access.staff_users SET mfa_confirmed_at = now() WHERE id = ?', [$me->id]))->toBe(1);

        expect($this->isDenied(fn () => DB::update('UPDATE access.staff_users SET password_hash = ? WHERE id = ?', ['x', $other->id])))->toBeTrue();
    });
});

it('lets no one change a credential before sign-in', function () {
    $user = signinStaff('a@gms.invalid', $this->secret);

    $this->asRole('gms_staff', null, function () use ($user) {
        expect($this->isDenied(fn () => DB::update('UPDATE access.staff_users SET password_hash = ? WHERE id = ?', ['x', $user->id])))->toBeTrue();
    });
});

it('lets no staff member change a name, e-mail address or status', function (string $column) {
    $me = signinStaff('me@gms.invalid', $this->secret);

    $this->asRole('gms_staff', $me->id, function () use ($me, $column) {
        expect($this->isDenied(fn () => DB::update("UPDATE access.staff_users SET {$column} = {$column} WHERE id = ?", [$me->id])))->toBeTrue();
    });
})->with(['name', 'email', 'status']);

it('never restores a used recovery code, and writes new codes only for oneself', function () {
    $me = signinStaff('me@gms.invalid', $this->secret, ['AAAA-BBBB-CCCC']);
    $other = signinStaff('other@gms.invalid', $this->secret, ['DDDD-EEEE-FFFF']);
    DB::table('access.mfa_recovery_codes')->where('staff_user_id', $me->id)->update(['used_at' => now()]);

    $this->asRole('gms_staff', $me->id, function () use ($me, $other) {
        // A used code is not even visible to UPDATE, and a code's hash cannot change.
        expect(DB::update('UPDATE access.mfa_recovery_codes SET used_at = NULL WHERE staff_user_id = ?', [$me->id]))->toBe(0)
            ->and($this->isDenied(fn () => DB::update("UPDATE access.mfa_recovery_codes SET code_hash = 'x' WHERE staff_user_id = ?", [$other->id])))->toBeTrue()
            ->and($this->isDenied(fn () => DB::update('UPDATE access.mfa_recovery_codes SET used_at = NULL WHERE staff_user_id = ?', [$other->id])))->toBeTrue()
            ->and($this->isDenied(fn () => DB::insert('INSERT INTO access.mfa_recovery_codes (staff_user_id, code_hash) VALUES (?, ?)', [$other->id, 'x'])))->toBeTrue()
            ->and(DB::delete('DELETE FROM access.mfa_recovery_codes WHERE staff_user_id = ?', [$other->id]))->toBe(0)
            ->and(DB::insert('INSERT INTO access.mfa_recovery_codes (staff_user_id, code_hash) VALUES (?, ?)', [$me->id, 'x']))->toBeTrue();
    });
});

it('runs a signed-in request with app.staff_id set, and a guest request without it', function () {
    $user = signinStaff('a@gms.invalid', $this->secret);
    asStaffRole();

    expect(DB::scalar("SELECT current_setting('app.staff_id', true)"))->toBeIn([null, '']);

    StaffSession::start(session()->driver());
    $this->actingAs($user)->get('/')->assertOk();
    expect(DB::scalar("SELECT current_setting('app.staff_id', true)"))->toBe($user->id);
});
