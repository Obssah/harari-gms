<?php

use App\Filament\Auth\Login;
use App\Models\MfaRecoveryCode;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| How staff credentials and sessions are made (ADR-0023; ASVS V7.2,
| V11.4; issue #751): a completed sign-in starts a new session ID of
| enough length, and passwords and recovery codes are Argon2id hashes,
| with no other kind accepted. Synthetic people only.
*/

const SCQ_PASSWORD = 'synthetic-password-scq';

function scqStaff(string $email, string $secret): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = SCQ_PASSWORD;
    $user->app_authentication_secret_enc = $secret;
    $user->mfa_confirmed_at = now();
    $user->save();

    return $user->refresh();
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    $this->secret = (new Google2FA)->generateSecretKey();
});

it('starts a new session ID when the sign-in is complete, not at the password step', function () {
    scqStaff('scq1@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');
    $before = session()->getId();

    $login = Livewire::test(Login::class)
        ->fillForm(['email' => 'scq1@gms.invalid', 'password' => SCQ_PASSWORD])
        ->call('authenticate');
    $afterPassword = session()->getId();

    $login->set('data.multiFactor.app.code', (new Google2FA)->getCurrentOtp($this->secret))->call('authenticate');
    $this->assertAuthenticated();

    expect($afterPassword)->toBe($before)
        ->and(session()->getId())->not->toBe($before);
});

it('makes session IDs of 40 letters and digits, about 238 bits', function () {
    session()->migrate(true);

    expect(session()->getId())->toMatch('/^[A-Za-z0-9]{40}$/')
        ->and(session()->isValidId(session()->getId()))->toBeTrue();
});

it('stores staff passwords and recovery codes as Argon2id hashes', function () {
    $user = scqStaff('scq2@gms.invalid', $this->secret);
    $code = MfaRecoveryCode::query()->create(['staff_user_id' => $user->id, 'code_hash' => Hash::make('synthetic-recovery-scq')]);

    $stored = DB::selectOne('SELECT password_hash FROM access.staff_users WHERE id = ?', [$user->id]);
    $codeHash = DB::scalar('SELECT code_hash FROM access.mfa_recovery_codes WHERE id = ?', [$code->id]);

    expect(password_get_info((string) $stored->password_hash)['algoName'])->toBe('argon2id')
        ->and(password_get_info((string) $codeHash)['algoName'])->toBe('argon2id')
        ->and(Hash::check(SCQ_PASSWORD, (string) $stored->password_hash))->toBeTrue();
});

it('accepts no hash of another kind, so a bcrypt hash put in the table signs no one in', function () {
    $bcrypt = password_hash(SCQ_PASSWORD, PASSWORD_BCRYPT);

    expect(fn () => Hash::check(SCQ_PASSWORD, $bcrypt))->toThrow(RuntimeException::class);
});

it('uses Argon2id with 64 MiB, 4 passes and no rehash when no setting says otherwise', function () {
    $config = (string) file_get_contents(dirname(__DIR__, 2).'/config/hashing.php');

    expect($config)->toContain("'driver' => env('HASH_DRIVER', 'argon2id')")
        ->toContain("'memory' => (int) env('ARGON_MEMORY', 65536)")
        ->toContain("'time' => (int) env('ARGON_TIME', 4)")
        ->toContain("'verify' => true")
        ->toContain("'rehash_on_login' => false")
        ->and((string) file_get_contents(dirname(__DIR__, 2).'/.env.example'))->not->toMatch('/^(HASH_DRIVER|ARGON_MEMORY|ARGON_TIME)=/m');
});
