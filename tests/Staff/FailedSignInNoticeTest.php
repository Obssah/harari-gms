<?php

use App\Filament\Auth\Login;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| A staff member is told, when they sign in, how many tries on their
| account failed since they last signed in (ASVS V6.3.5; issue #817;
| Q232). As in StaffLockoutAndSessionTest, fixtures are written by the
| test superuser and the site runs as gms_staff. Synthetic people only.
*/

const FSN_PASSWORD = 'synthetic-password-4';

function fsnStaff(string $email, string $secret): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = FSN_PASSWORD;
    $user->app_authentication_secret_enc = $secret;
    $user->mfa_confirmed_at = now();
    $user->save();

    return $user->refresh();
}

function fsnPassword(string $email, string $password = FSN_PASSWORD): Testable
{
    // Filament's per-IP limit (5 a minute) is not what these tests are about.
    Cache::flush();

    return Livewire::test(Login::class)
        ->fillForm(['email' => $email, 'password' => $password])
        ->call('authenticate');
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    $this->secret = (new Google2FA)->generateSecretKey();
});

it('tells the person how many tries failed since they last signed in, and keeps the notice until they close it', function () {
    fsnStaff('notice1@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');

    fsnPassword('notice1@gms.invalid', 'wrong-password')->assertHasFormErrors(['email']);
    fsnPassword('notice1@gms.invalid', 'wrong-password')->assertHasFormErrors(['email']);
    $this->assertGuest();

    fsnPassword('notice1@gms.invalid')
        ->set('data.multiFactor.app.code', (new Google2FA)->getCurrentOtp($this->secret))
        ->call('authenticate')
        ->assertNotified(Notification::make()
            ->warning()
            ->title('2 sign-ins to your account failed since you last signed in.')
            ->body('A wrong password or a wrong code was given. If it was not you, change your password and tell an administrator.')
            ->persistent());
    $this->assertAuthenticated();
});

it('counts a wrong code after the right password as a failed try', function () {
    fsnStaff('notice2@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');

    $login = fsnPassword('notice2@gms.invalid');
    $login->set('data.multiFactor.app.code', '000000')->call('authenticate');
    $this->assertGuest();

    $login->set('data.multiFactor.app.code', (new Google2FA)->getCurrentOtp($this->secret))
        ->call('authenticate')
        ->assertNotified('One sign-in to your account failed since you last signed in.');
    $this->assertAuthenticated();
});

it('says nothing when no try failed', function () {
    fsnStaff('notice3@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');

    fsnPassword('notice3@gms.invalid')
        ->set('data.multiFactor.app.code', (new Google2FA)->getCurrentOtp($this->secret))
        ->call('authenticate')
        ->assertNotNotified();
    $this->assertAuthenticated();
});

it('counts only the tries since the last sign-in, not those before it', function () {
    $user = fsnStaff('notice4@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');

    fsnPassword('notice4@gms.invalid', 'wrong-password');
    DB::statement('RESET ROLE');
    try {
        // A sign-in in between, as access.sign_in_succeeded() leaves it.
        DB::update('UPDATE access.staff_users SET failed_sign_ins = 0 WHERE id = ?', [$user->id]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
    fsnPassword('notice4@gms.invalid', 'wrong-password');

    fsnPassword('notice4@gms.invalid')
        ->set('data.multiFactor.app.code', (new Google2FA)->getCurrentOtp($this->secret))
        ->call('authenticate')
        ->assertNotified('One sign-in to your account failed since you last signed in.');
});
