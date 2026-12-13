<?php

use App\Filament\Auth\EditProfile;
use App\Models\StaffUser;
use App\Rules\NotBreachedPassword;
use App\Support\Auth\StaffSessionRegistry;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The staff profile and the password rules (ADR-0023; asvs-mapping.md V6.2;
| resources/security/README.md). The site runs as gms_staff. Synthetic
| people and passwords only.
*/

const PROFILE_PASSWORD = 'synthetic-password-4';
const PROFILE_NEW_PASSWORD = 'harar gate at dawn, jugol 1887';

function profileStaff(string $email): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = PROFILE_PASSWORD;
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    return $user->refresh();
}

function profileChange(string $password, string $current = PROFILE_PASSWORD, ?string $confirmation = null)
{
    return Livewire::test(EditProfile::class)
        ->fillForm([
            'password' => $password,
            'passwordConfirmation' => $confirmation ?? $password,
            'currentPassword' => $current,
        ])
        ->call('save');
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    $this->user = profileStaff('profile1@gms.invalid');
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->user);
});

it('shows only the password fields, not name or email', function () {
    Livewire::test(EditProfile::class)
        ->assertFormFieldExists('password')
        ->assertFormFieldDoesNotExist('name')
        ->assertFormFieldDoesNotExist('email');
});

it('changes the password as gms_staff in the person\'s own context, and audits it without an IP', function () {
    profileChange(PROFILE_NEW_PASSWORD)->assertHasNoFormErrors();

    DB::statement('RESET ROLE');
    $event = DB::selectOne('SELECT action, host(source_ip) AS ip FROM audit.events WHERE actor_ref = ?', [$this->user->id]);

    expect(Hash::check(PROFILE_NEW_PASSWORD, (string) $this->user->refresh()->password_hash))->toBeTrue()
        ->and($event->action)->toBe('auth.password_changed')
        ->and($event->ip)->toBeNull();
});

it('ends the person\'s other sessions when the password changes, and audits each (#753, Q209)', function () {
    $registry = app(StaffSessionRegistry::class);
    $handler = session()->driver()->getHandler();
    $registry->add($this->user->id, session()->getId());
    foreach (['synthetic-session-profile-elsewhere-00001', 'synthetic-session-profile-elsewhere-00002'] as $id) {
        $handler->write($id, serialize(['_token' => 'synthetic']));
        $registry->add($this->user->id, $id);
    }

    profileChange(PROFILE_NEW_PASSWORD)->assertHasNoFormErrors();

    expect($handler->read('synthetic-session-profile-elsewhere-00001'))->toBe('')
        ->and($handler->read('synthetic-session-profile-elsewhere-00002'))->toBe('')
        ->and(array_column($registry->list($this->user->id, session()->getId(), $handler), 'current'))->toBe([true]);

    DB::statement('RESET ROLE');
    expect(array_map(fn (object $row): array => [$row->action, $row->data], DB::select('SELECT action, data::text AS data FROM audit.events WHERE actor_ref = ? ORDER BY id', [$this->user->id])))
        ->toBe([
            ['auth.password_changed', '{}'],
            ['auth.session_ended', '{"reason": "password_changed"}'],
            ['auth.session_ended', '{"reason": "password_changed"}'],
        ]);
});

it('ends no session when the password change is refused', function () {
    $handler = session()->driver()->getHandler();
    $handler->write('synthetic-session-profile-elsewhere-00003', serialize(['_token' => 'synthetic']));
    app(StaffSessionRegistry::class)->add($this->user->id, 'synthetic-session-profile-elsewhere-00003');

    profileChange(PROFILE_NEW_PASSWORD, current: 'not-my-password')->assertHasFormErrors(['currentPassword']);

    expect($handler->read('synthetic-session-profile-elsewhere-00003'))->not->toBe('');
});

it('refuses a change without the right current password', function () {
    profileChange(PROFILE_NEW_PASSWORD, current: 'not-my-password')->assertHasFormErrors(['currentPassword']);

    expect(Hash::check(PROFILE_PASSWORD, (string) $this->user->refresh()->password_hash))->toBeTrue();
});

it('refuses breached, short and over-long passwords', function (string $password) {
    profileChange($password)->assertHasFormErrors(['password']);

    expect(Hash::check(PROFILE_PASSWORD, (string) $this->user->refresh()->password_hash))->toBeTrue();
})->with([
    'breached' => ['iloveyou12'],
    'breached, other case' => ['ILoveYou12'],
    'seven characters' => ['jugol87'],
    '129 characters' => [str_repeat('harar-', 21).'abc'],
]);

it('accepts long passphrases with spaces and Ge\'ez letters, and no composition rules', function (string $password) {
    expect(Validator::make(['p' => $password], ['p' => Password::default()])->passes())->toBeTrue();
})->with([
    'lower-case words' => ['coffee berries and wheat'],
    'Ge\'ez' => ['ሐረር ጀጎል ግንብ ቡና'],
    '64 characters' => [str_repeat('abcdefgh', 8)],
    '128 characters' => [str_repeat('abcdefgh', 16)],
]);

it('reads the local list only: no network call is possible from the rule', function () {
    $source = (string) file_get_contents(app_path('Rules/NotBreachedPassword.php'));

    expect($source)->not->toContain('Http::')
        ->not->toContain('curl')
        ->not->toContain('uncompromised')
        ->and((new ReflectionClass(NotBreachedPassword::class))->isFinal())->toBeTrue();
});
