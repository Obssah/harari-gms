<?php

use App\Filament\Auth\EditProfile;
use App\Models\StaffUser;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| Changing the second factor asks for it again (ASVS V7.5.1; issue #759;
| Q212). On the profile page, turning the authenticator app off and making
| new recovery codes each need the current password and a current code from
| the app (or, to turn it off, an unused recovery code), five tries a
| minute. The site runs as gms_staff. Synthetic people and codes only.
*/

const MFR_PASSWORD = 'synthetic-password-4';
const MFR_RECOVERY_CODE = 'synthetic-recovery-1';

function mfrStaff(string $email): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = MFR_PASSWORD;
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();
    $user->saveAppAuthenticationRecoveryCodes([Hash::make(MFR_RECOVERY_CODE), Hash::make('synthetic-recovery-2')]);

    return $user->refresh();
}

function mfrAction(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent('app', 'content');
}

function mfrCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

/** @return list<string> */
function mfrHashes(StaffUser $user): array
{
    return array_values(DB::table('access.mfa_recovery_codes')
        ->where('staff_user_id', $user->id)->whereNull('used_at')->orderBy('code_hash')->pluck('code_hash')->all());
}

beforeEach(function () {
    Cache::flush();
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    $this->user = mfrStaff('mfr1@gms.invalid');
    $this->secret = $this->user->getAppAuthenticationSecret();
    $this->hashes = mfrHashes($this->user);
    DB::statement('SET ROLE gms_staff');
    // As SetStaffContext does for each Livewire request (Livewire::test
    // skips the middleware): the writes are the person's own, under RLS.
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$this->user->id]);
    $this->actingAs($this->user);
});

it('keeps the authenticator app on without a code, or with a wrong one', function (string $code) {
    Livewire::test(EditProfile::class)
        ->callAction(mfrAction('disableAppAuthentication'), ['password' => MFR_PASSWORD, 'code' => $code])
        ->assertHasActionErrors(['code']);

    expect($this->user->refresh()->getAppAuthenticationSecret())->toBe($this->secret)
        ->and($this->user->mfa_confirmed_at)->not->toBeNull()
        ->and(mfrHashes($this->user))->toBe($this->hashes);
})->with([[''], ['000000'], ['12345']]);

it('changes nothing with the right code but without the current password, or a wrong one', function (string $action, string $password) {
    Livewire::test(EditProfile::class)
        ->callAction(mfrAction($action), ['password' => $password, 'code' => mfrCode($this->user)])
        ->assertHasActionErrors(['password']);

    expect($this->user->refresh()->getAppAuthenticationSecret())->toBe($this->secret)
        ->and(mfrHashes($this->user))->toBe($this->hashes);
})->with([
    ['disableAppAuthentication', ''],
    ['disableAppAuthentication', 'not-the-password'],
    ['regenerateAppAuthenticationRecoveryCodes', ''],
    ['regenerateAppAuthenticationRecoveryCodes', 'not-the-password'],
]);

it('turns the authenticator app off, and its recovery codes with it, after the password and a current code', function () {
    Livewire::test(EditProfile::class)
        ->callAction(mfrAction('disableAppAuthentication'), ['password' => MFR_PASSWORD, 'code' => mfrCode($this->user)])
        ->assertHasNoActionErrors();

    expect($this->user->refresh()->getAppAuthenticationSecret())->toBeNull()
        ->and($this->user->mfa_confirmed_at)->toBeNull()
        ->and(mfrHashes($this->user))->toBe([]);
});

it('turns the authenticator app off with an unused recovery code, not a wrong one', function () {
    Livewire::test(EditProfile::class)
        ->callAction(mfrAction('disableAppAuthentication'), ['password' => MFR_PASSWORD, 'useRecoveryCode' => true, 'recoveryCode' => 'synthetic-recovery-9'])
        ->assertHasActionErrors(['recoveryCode']);
    expect($this->user->refresh()->getAppAuthenticationSecret())->toBe($this->secret);

    Livewire::test(EditProfile::class)
        ->callAction(mfrAction('disableAppAuthentication'), ['password' => MFR_PASSWORD, 'useRecoveryCode' => true, 'recoveryCode' => MFR_RECOVERY_CODE])
        ->assertHasNoActionErrors();
    expect($this->user->refresh()->getAppAuthenticationSecret())->toBeNull();
});

it('keeps the recovery codes without a current code, or with a wrong one', function (string $code) {
    Livewire::test(EditProfile::class)
        ->callAction(mfrAction('regenerateAppAuthenticationRecoveryCodes'), ['password' => MFR_PASSWORD, 'code' => $code])
        ->assertHasActionErrors(['code']);

    expect(mfrHashes($this->user->refresh()))->toBe($this->hashes);
})->with([[''], ['000000']]);

it('makes new recovery codes after the password and a current code, and the old ones stop working', function () {
    Livewire::test(EditProfile::class)
        ->callAction(mfrAction('regenerateAppAuthenticationRecoveryCodes'), ['password' => MFR_PASSWORD, 'code' => mfrCode($this->user)])
        ->assertHasNoActionErrors();

    $new = mfrHashes($this->user->refresh());
    expect($new)->not->toBe([])
        ->and(array_intersect($new, $this->hashes))->toBe([]);
});

it('takes five tries a minute to turn the app off, then refuses even the right code', function () {
    foreach (range(1, 5) as $try) {
        Livewire::test(EditProfile::class)
            ->callAction(mfrAction('disableAppAuthentication'), ['password' => MFR_PASSWORD, 'code' => '000000'])
            ->assertHasActionErrors(['code']);
    }

    // Filament limits the action to five calls a minute, and the tries of the
    // account to five as well; the first answers with a notification.
    Livewire::test(EditProfile::class)
        ->callAction(mfrAction('disableAppAuthentication'), ['password' => MFR_PASSWORD, 'code' => mfrCode($this->user)])
        ->assertNotified();

    expect($this->user->refresh()->getAppAuthenticationSecret())->toBe($this->secret);
});
