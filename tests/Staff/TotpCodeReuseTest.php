<?php

use App\Filament\Auth\Login;
use App\Models\StaffUser;
use App\Support\Auth\TotpVerifier;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| A code from the authenticator app works once (ASVS V6.5.1; RFC 6238
| §5.2; issue #765; Q215). Once a code has signed a staff member in, that
| code, and any code from an earlier time step, is refused: at a second
| sign-in, and for a step-up, which shares the record of the last accepted
| step (TotpVerifier). The record is kept in the cache, by the secret's
| hash. The site runs as gms_staff. Synthetic people and codes only.
*/

const TCR_PASSWORD = 'synthetic-password-6';

function tcrStaff(string $email, string $secret): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = TCR_PASSWORD;
    $user->app_authentication_secret_enc = $secret;
    $user->mfa_confirmed_at = now();
    $user->save();

    return $user->refresh();
}

/** The password step, then the code step, as the sign-in page does. */
function tcrSignIn(string $email, string $code): Testable
{
    return Livewire::test(Login::class)
        ->fillForm(['email' => $email, 'password' => TCR_PASSWORD])
        ->call('authenticate')
        ->set('data.multiFactor.app.code', $code)
        ->call('authenticate');
}

/** The code of the time step $steps before the current one. */
function tcrCodeBefore(string $secret, int $steps): string
{
    $google2fa = new Google2FA;

    return $google2fa->oathTotp($secret, $google2fa->getTimestamp() - $steps);
}

beforeEach(function () {
    Cache::flush();
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    $this->secret = (new Google2FA)->generateSecretKey();
    $this->user = tcrStaff('tcr1@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');
});

it('accepts a code from an earlier time step while none newer was used', function () {
    tcrSignIn('tcr1@gms.invalid', tcrCodeBefore($this->secret, 1));

    $this->assertAuthenticatedAs($this->user);
});

it('refuses a code that already signed the person in, at the next sign-in', function () {
    $code = (new Google2FA)->getCurrentOtp($this->secret);
    tcrSignIn('tcr1@gms.invalid', $code);
    $this->assertAuthenticatedAs($this->user);

    Filament::auth()->logout();
    tcrSignIn('tcr1@gms.invalid', $code)->assertHasErrors();

    $this->assertGuest();
});

it('refuses a code from an earlier time step once a newer one was used', function () {
    tcrSignIn('tcr1@gms.invalid', (new Google2FA)->getCurrentOtp($this->secret));
    Filament::auth()->logout();

    tcrSignIn('tcr1@gms.invalid', tcrCodeBefore($this->secret, 1))->assertHasErrors();

    $this->assertGuest();
});

it('refuses the code that signed the person in for a step-up', function () {
    $code = (new Google2FA)->getCurrentOtp($this->secret);
    tcrSignIn('tcr1@gms.invalid', $code);
    $this->assertAuthenticatedAs($this->user);

    expect(app(TotpVerifier::class)->verify($this->user, $code))->toBeFalse()
        ->and(app(TotpVerifier::class)->verify($this->user, tcrCodeBefore($this->secret, 1)))->toBeFalse();
});

it('keeps each person\'s record apart: one person\'s code does not spend another\'s step', function () {
    DB::statement('RESET ROLE');
    $otherSecret = (new Google2FA)->generateSecretKey();
    $other = tcrStaff('tcr2@gms.invalid', $otherSecret);
    DB::statement('SET ROLE gms_staff');

    tcrSignIn('tcr1@gms.invalid', (new Google2FA)->getCurrentOtp($this->secret));
    $this->assertAuthenticatedAs($this->user);
    Filament::auth()->logout();

    tcrSignIn('tcr2@gms.invalid', (new Google2FA)->getCurrentOtp($otherSecret));
    $this->assertAuthenticatedAs($other);
});

it('keeps the record in the shared cache store, so every request and server sees it', function () {
    $config = (string) file_get_contents(base_path('config/cache.php'));
    $example = (string) file_get_contents(base_path('.env.example'));

    // The array store forgets the record at the end of each request: a code could then be used again.
    expect($config)->toContain("'default' => env('CACHE_STORE', 'redis')")
        ->and($example)->toMatch('/^CACHE_STORE=redis$/m');
});
