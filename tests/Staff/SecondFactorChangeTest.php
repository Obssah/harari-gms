<?php

use App\Filament\Auth\EditProfile;
use App\Models\StaffUser;
use App\Support\Auth\StaffSessionRegistry;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| A change to the second factor is audited and ends the person's other
| sessions (ASVS V7.4.3, V7.5; issue #761; Q213), as a new password does
| (Q209). On the profile page: setting up the authenticator app, turning it
| off and making new recovery codes. A refused change writes nothing and
| ends nothing. The site runs as gms_staff. Synthetic people and codes only.
*/

const SFC_PASSWORD = 'synthetic-password-5';

const SFC_ELSEWHERE = ['synthetic-session-sfc-elsewhere-00001', 'synthetic-session-sfc-elsewhere-00002'];

function sfcStaff(string $email, bool $withApp): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = SFC_PASSWORD;
    if ($withApp) {
        $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
        $user->mfa_confirmed_at = now();
    }
    $user->save();
    if ($withApp) {
        $user->saveAppAuthenticationRecoveryCodes([Hash::make('synthetic-recovery-sfc-1')]);
    }

    return $user->refresh();
}

function sfcAction(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent('app', 'content');
}

function sfcCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

/** Starts as the person: two other sessions of theirs are open. */
function sfcSignIn(StaffUser $user): void
{
    $registry = app(StaffSessionRegistry::class);
    $handler = session()->driver()->getHandler();
    $registry->add($user->id, session()->getId());
    foreach (SFC_ELSEWHERE as $id) {
        $handler->write($id, serialize(['_token' => 'synthetic']));
        $registry->add($user->id, $id);
    }

    DB::statement('SET ROLE gms_staff');
    // As SetStaffContext does for each Livewire request (Livewire::test
    // skips the middleware): the writes are the person's own, under RLS.
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$user->id]);
    test()->actingAs($user);
}

/** @return list<array{string, string, string|null}> */
function sfcEvents(StaffUser $user): array
{
    DB::statement('RESET ROLE');

    return array_map(
        fn (object $row): array => [$row->action, $row->data, $row->ip],
        DB::select('SELECT action, data::text AS data, host(source_ip) AS ip FROM audit.events WHERE actor_ref = ? ORDER BY id', [$user->id]),
    );
}

/** @return list<array{string, string, string|null}> */
function sfcExpected(string $change): array
{
    return [
        [$change, '{}', null],
        ['auth.session_ended', '{"reason": "mfa_changed"}', null],
        ['auth.session_ended', '{"reason": "mfa_changed"}', null],
    ];
}

function sfcOthersEnded(bool $ended): void
{
    $handler = session()->driver()->getHandler();
    foreach (SFC_ELSEWHERE as $id) {
        expect($handler->read($id) === '')->toBe($ended);
    }
}

/** Sets up the app with a code for the secret the modal offered. */
function sfcSetUp(string $password, bool $rightCode): Testable
{
    $component = Livewire::test(EditProfile::class)->mountAction(sfcAction('setUpAppAuthentication'));
    $encrypted = $component->get('mountedActions')[0]['arguments']['encrypted'];
    $secret = decrypt($encrypted)['secret'];
    $code = $rightCode ? (new Google2FA)->getCurrentOtp($secret) : '000000';

    return $component->fillForm(['password' => $password, 'code' => $code])->callMountedAction();
}

beforeEach(function () {
    Cache::flush();
    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

it('audits setting up the app and ends the other sessions, keeping this one', function () {
    $user = sfcStaff('sfc1@gms.invalid', withApp: false);
    sfcSignIn($user);

    sfcSetUp(SFC_PASSWORD, rightCode: true)->assertHasNoFormErrors();

    expect($user->refresh()->getAppAuthenticationSecret())->not->toBeNull()
        ->and(array_column(app(StaffSessionRegistry::class)->list($user->id, session()->getId(), session()->driver()->getHandler()), 'current'))->toBe([true])
        ->and(sfcEvents($user))->toBe(sfcExpected('auth.mfa_set_up'));
    sfcOthersEnded(true);
});

it('audits turning the app off and ends the other sessions', function () {
    $user = sfcStaff('sfc2@gms.invalid', withApp: true);
    sfcSignIn($user);

    Livewire::test(EditProfile::class)
        ->callAction(sfcAction('disableAppAuthentication'), ['password' => SFC_PASSWORD, 'code' => sfcCode($user)])
        ->assertHasNoActionErrors();

    expect($user->refresh()->getAppAuthenticationSecret())->toBeNull()
        ->and(sfcEvents($user))->toBe(sfcExpected('auth.mfa_turned_off'));
    sfcOthersEnded(true);
});

it('audits new recovery codes and ends the other sessions', function () {
    $user = sfcStaff('sfc3@gms.invalid', withApp: true);
    sfcSignIn($user);

    Livewire::test(EditProfile::class)
        ->callAction(sfcAction('regenerateAppAuthenticationRecoveryCodes'), ['password' => SFC_PASSWORD, 'code' => sfcCode($user)])
        ->assertHasNoActionErrors();

    expect(sfcEvents($user))->toBe(sfcExpected('auth.mfa_recovery_codes_renewed'));
    sfcOthersEnded(true);
});

it('writes nothing and ends nothing when a set-up is refused', function (string $password, bool $rightCode) {
    $user = sfcStaff('sfc4@gms.invalid', withApp: false);
    sfcSignIn($user);

    sfcSetUp($password, $rightCode);

    expect($user->refresh()->getAppAuthenticationSecret())->toBeNull()
        ->and(sfcEvents($user))->toBe([]);
    sfcOthersEnded(false);
})->with([
    'wrong code' => [SFC_PASSWORD, false],
    'wrong password' => ['not-my-password', true],
]);

it('records nothing when Filament drops a set-up that was started for another person', function () {
    $other = sfcStaff('sfc6@gms.invalid', withApp: false);
    $user = sfcStaff('sfc7@gms.invalid', withApp: false);
    $this->actingAs($other);
    $component = Livewire::test(EditProfile::class)->mountAction(sfcAction('setUpAppAuthentication'));
    $secret = decrypt($component->get('mountedActions')[0]['arguments']['encrypted'])['secret'];

    sfcSignIn($user);
    $component->fillForm(['password' => SFC_PASSWORD, 'code' => (new Google2FA)->getCurrentOtp($secret)])->callMountedAction();

    expect($user->refresh()->getAppAuthenticationSecret())->toBeNull()
        ->and(sfcEvents($user))->toBe([]);
    sfcOthersEnded(false);
});

it('writes nothing and ends nothing when turning off or new codes are refused', function (string $action, bool $rightPassword, bool $rightCode) {
    $user = sfcStaff('sfc5@gms.invalid', withApp: true);
    sfcSignIn($user);
    $secret = $user->getAppAuthenticationSecret();

    Livewire::test(EditProfile::class)
        ->callAction(sfcAction($action), [
            'password' => $rightPassword ? SFC_PASSWORD : 'not-my-password',
            'code' => $rightCode ? sfcCode($user) : '000000',
        ])
        ->assertHasActionErrors();

    expect($user->refresh()->getAppAuthenticationSecret())->toBe($secret)
        ->and(sfcEvents($user))->toBe([]);
    sfcOthersEnded(false);
})->with([
    'turn off, wrong code' => ['disableAppAuthentication', true, false],
    'turn off, wrong password' => ['disableAppAuthentication', false, true],
    'new codes, wrong code' => ['regenerateAppAuthenticationRecoveryCodes', true, false],
    'new codes, wrong password' => ['regenerateAppAuthenticationRecoveryCodes', false, true],
]);
