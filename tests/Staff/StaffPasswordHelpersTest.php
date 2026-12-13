<?php

use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| Passwords work with the tools people use, and do not expire (ASVS
| V6.2.7, V6.2.10; issue #767; Q216). The staff sign-in and profile pages
| let a password be pasted and offer it to password managers by the
| standard autocomplete names; nothing on them blocks paste. A password
| set years ago still signs in, with no prompt to change it, and no column
| or rule records a password's age. Synthetic people only.
*/

const PWH_PASSWORD = 'synthetic-password-7';

function pwhStaff(string $email): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = PWH_PASSWORD;
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    return $user->refresh();
}

/** @return list<string> the page's password inputs */
function pwhPasswordInputs(string $html): array
{
    preg_match_all('/<input\b[^>]*type="password"[^>]*>/', $html, $found);

    return $found[0];
}

/** True when the page carries a handler that could stop a paste. */
function pwhBlocksPaste(string $html): bool
{
    return preg_match('/\b(on|x-on:|@)(paste|copy|cut|drop)\b/i', $html) === 1;
}

beforeEach(function () {
    Cache::flush();
    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

it('offers the sign-in password to password managers and blocks no paste', function () {
    $html = (string) $this->get('/login')->assertOk()->getContent();
    $inputs = pwhPasswordInputs($html);

    expect($inputs)->toHaveCount(1)
        ->and($inputs[0])->toContain('autocomplete="current-password"')
        ->and(pwhBlocksPaste($html))->toBeFalse();
});

it('marks the new and current passwords on the profile page for password managers, and blocks no paste', function () {
    $user = pwhStaff('pwh1@gms.invalid');
    StaffSession::start(session()->driver());
    $this->actingAs($user);

    $page = (string) $this->get('/profile')->assertOk()->getContent();

    // The confirmation and current-password fields show once a new password is typed.
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$user->id]);
    $html = Livewire::test(EditProfile::class)->set('data.password', 'another-synthetic-9')->html();
    $autocomplete = array_map(
        fn (string $input): string => preg_match('/autocomplete="([^"]*)"/', $input, $match) === 1 ? $match[1] : '',
        pwhPasswordInputs($html),
    );

    expect($autocomplete)->toBe(['new-password', 'new-password', 'current-password'])
        ->and(pwhBlocksPaste($html))->toBeFalse()
        ->and(pwhPasswordInputs($page))->toHaveCount(1)
        ->and(pwhBlocksPaste($page))->toBeFalse();
});

it('signs in with a password set years ago, and asks for no new one', function () {
    $user = pwhStaff('pwh2@gms.invalid');
    DB::update("UPDATE access.staff_users SET created_at = now() - interval '3 years', updated_at = now() - interval '3 years' WHERE id = ?", [$user->id]);
    DB::statement('SET ROLE gms_staff');

    $login = Livewire::test(Login::class)
        ->fillForm(['email' => 'pwh2@gms.invalid', 'password' => PWH_PASSWORD])
        ->call('authenticate')
        ->set('data.multiFactor.app.code', (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret()))
        ->call('authenticate');

    $login->assertHasNoErrors()->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('keeps no record of a password\'s age that a rule could expire it by', function () {
    $sources = collect([
        ...File::allFiles(base_path('app')),
        ...File::allFiles(base_path('database/migrations')),
        ...File::allFiles(base_path('config')),
    ])->filter(fn (SplFileInfo $file): bool => $file->getExtension() === 'php');

    $found = $sources
        ->filter(fn (SplFileInfo $file): bool => preg_match('/password_(changed|set|updated|rotated|expires?)_(at|on)\b|password_expir|passwordExpir|password_age\b/i', (string) file_get_contents($file->getPathname())) === 1)
        ->map(fn (SplFileInfo $file): string => str_replace(base_path().'/', '', $file->getPathname()))
        ->values()
        ->all();

    expect($sources->count())->toBeGreaterThan(100)
        ->and($found)->toBe([]);
});
