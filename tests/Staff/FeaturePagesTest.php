<?php

use App\Filament\Admin\Pages\AiSwitchesPage;
use App\Filament\Admin\Pages\FeatureFlagsPage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| D13 feature flags and AI kill switches in the admin panel
| (staff-console-map.md §5; Q93; ADR-0012 rule 1; issue #410). Fixtures by
| the test superuser; the site itself as gms_staff. Synthetic people only.
*/

const FTP_REASON = 'Synthetic: evaluated and approved for the pilot.';

function ftpStaff(string $email, ?string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-ftp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    if ($role !== null) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
    }

    return $user->refresh();
}

function ftpCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function ftpOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

function ftpFlag(string $key): bool
{
    return (bool) ftpOwner(fn () => DB::scalar('SELECT enabled FROM config.feature_flags WHERE key = ?', [$key]));
}

/** @return list<string> the languages $capability is on in */
function ftpOn(string $capability): array
{
    return ftpOwner(fn () => array_map(fn (object $r): string => $r->locale, DB::select(
        'SELECT locale FROM ai.capability_switches WHERE capability = ? AND enabled ORDER BY locale', [$capability],
    )));
}

/** @return list<string> the audit actions recorded for $user, oldest first */
function ftpEvents(StaffUser $user): array
{
    return ftpOwner(fn () => array_map(fn (object $r): string => $r->action, DB::select('SELECT action FROM audit.events WHERE actor_ref = ? ORDER BY id', [$user->id])));
}

/**
 * The titles of every notification sent so far, in order, pulled the way
 * Filament's assertNotified pulls them, so one check sees them all.
 *
 * @return list<string>
 */
function ftpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ftp');
    $this->approver = $this->staff('Approver Ftp');
    $this->admin = ftpStaff('admin.ftp@gms.invalid', 'administrator');
    $this->officer = ftpStaff('officer.ftp@gms.invalid', 'case_officer');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

it('opens both pages to administrators only', function () {
    $this->actingAs($this->admin);

    expect(array_keys((new FeatureFlagsPage)->rows()))->toBe([
        'channel.sms_inbound', 'citizen.fayda_sign_in', 'intake.voice_notes', 'locale.so', 'public.statistics',
        'channel.foreign_email', 'channel.foreign_sms', 'channel.push', 'channel.telegram',
    ])
        ->and((new AiSwitchesPage)->rows())->toHaveCount(32)
        ->and((new AiSwitchesPage)->rows()['category:har']['language'])->toBe('Harari');

    Livewire::test(FeatureFlagsPage::class)->assertOk()->assertCanSeeTableRecords(['locale.so', 'channel.telegram']);
    Livewire::test(AiSwitchesPage::class)->assertOk()->assertCanSeeTableRecords(['category:har', 'transcription:en']);

    $this->actingAs($this->officer);
    expect(FeatureFlagsPage::canAccess())->toBeFalse()
        ->and(AiSwitchesPage::canAccess())->toBeFalse();
    Livewire::test(FeatureFlagsPage::class)->assertForbidden();
    Livewire::test(AiSwitchesPage::class)->assertForbidden();
});

it('says what every flag does and when, with Fayda sign-in marked for a later release', function () {
    $this->actingAs($this->admin);

    foreach (array_keys((new FeatureFlagsPage)->rows()) as $key) {
        expect(FeatureFlagsPage::about($key)[0])->not->toBe('No description yet.');
    }
    expect(FeatureFlagsPage::about('unknown.flag'))->toBe(['No description yet.', '—']);

    Livewire::test(FeatureFlagsPage::class)->assertOk()
        ->assertSee('What it does')
        ->assertSee('Citizens sign in with their Fayda national ID.')
        ->assertSee('Later release: not used at the first release; needs Fayda onboarding with NIDP.')
        ->assertSee('First release: install FFmpeg on the worker host first.');
});

it('turns a flag on with a reason and a fresh code, and offers no Turn on for a locked flag', function () {
    $this->actingAs($this->admin);

    Livewire::test(FeatureFlagsPage::class)
        ->assertTableActionVisible('turnOn', 'locale.so')
        ->assertTableActionHidden('turnOff', 'locale.so')
        ->assertTableActionHidden('turnOn', 'channel.telegram')
        ->assertTableActionHidden('turnOff', 'channel.telegram')
        ->callTableAction('turnOn', 'locale.so', ['reason' => FTP_REASON, 'step_up_code' => ftpCode($this->admin)])
        ->assertHasNoTableActionErrors();

    expect(ftpNotices())->toBe(['Saved'])
        ->and(ftpFlag('locale.so'))->toBeTrue()
        ->and(ftpEvents($this->admin))->toBe(['auth.step_up', 'config.feature_flag_changed']);

    Livewire::test(FeatureFlagsPage::class)
        ->assertTableActionHidden('turnOn', 'locale.so')
        ->assertTableActionVisible('turnOff', 'locale.so');
});

it('refuses a wrong code for a flag and changes nothing', function () {
    $this->actingAs($this->admin);
    $wrong = ftpCode($this->admin) === '000000' ? '111111' : '000000';

    Livewire::test(FeatureFlagsPage::class)
        ->callTableAction('turnOn', 'public.statistics', ['reason' => FTP_REASON, 'step_up_code' => $wrong]);

    expect(ftpNotices())->toBe(['That code is not right. Try the newest code.'])
        ->and(ftpFlag('public.statistics'))->toBeFalse()
        ->and(ftpEvents($this->admin))->toBe(['auth.step_up_failed']);
});

it('turns a flag off with a reason and no code', function () {
    ftpOwner(fn () => DB::update("UPDATE config.feature_flags SET enabled = true WHERE key = 'intake.voice_notes'"));
    $this->actingAs($this->admin);

    Livewire::test(FeatureFlagsPage::class)
        ->callTableAction('turnOff', 'intake.voice_notes', ['reason' => FTP_REASON])
        ->assertHasNoTableActionErrors();

    expect(ftpNotices())->toBe(['Saved'])
        ->and(ftpFlag('intake.voice_notes'))->toBeFalse()
        ->and(ftpEvents($this->admin))->toBe(['config.feature_flag_changed']);
});

it('turns an AI capability on in one language with a fresh code, never Harari translation or transcription', function () {
    $this->actingAs($this->admin);

    Livewire::test(AiSwitchesPage::class)
        ->assertTableActionHidden('turnOn', 'translation:har')
        ->assertTableActionHidden('turnOn', 'transcription:har')
        ->assertTableActionVisible('turnOn', 'translation:am')
        ->assertTableActionVisible('turnOn', 'category:har')
        ->callTableAction('turnOn', 'category:am', ['reason' => FTP_REASON, 'step_up_code' => ftpCode($this->admin)])
        ->assertHasNoTableActionErrors();

    expect(ftpNotices())->toBe(['Saved'])
        ->and(ftpOn('category'))->toBe(['am'])
        ->and(ftpEvents($this->admin))->toBe(['auth.step_up', 'ai.capability_switch_changed']);
});

it('turns one language off with a reason and no code', function () {
    ftpOwner(fn () => DB::update("UPDATE ai.capability_switches SET enabled = true WHERE capability = 'spam' AND locale IN ('am', 'en')"));
    $this->actingAs($this->admin);

    Livewire::test(AiSwitchesPage::class)
        ->callTableAction('turnOff', 'spam:en', ['reason' => FTP_REASON]);

    expect(ftpNotices())->toBe(['Saved'])
        ->and(ftpOn('spam'))->toBe(['am']);
});

it('kills a capability in every language at once with a reason and no code', function () {
    ftpOwner(fn () => DB::update("UPDATE ai.capability_switches SET enabled = true WHERE capability = 'redaction' AND locale IN ('om', 'am', 'en')"));
    $this->actingAs($this->admin);

    Livewire::test(AiSwitchesPage::class)
        ->callTableAction('killSwitch', data: ['capability' => 'redaction', 'reason' => FTP_REASON])
        ->assertHasNoTableActionErrors();

    expect(ftpNotices())->toBe(['Saved'])
        ->and(ftpOn('redaction'))->toBe([])
        ->and(ftpEvents($this->admin))->toBe(['ai.capability_switch_changed']);

    Livewire::test(AiSwitchesPage::class)
        ->callTableAction('killSwitch', data: ['capability' => 'redaction', 'reason' => FTP_REASON]);

    expect(ftpNotices())->toBe(['Nothing changed']);
});

it('checks the kill switch form', function () {
    $this->actingAs($this->admin);

    Livewire::test(AiSwitchesPage::class)
        ->callTableAction('killSwitch', data: ['capability' => null, 'reason' => 'short'])
        ->assertHasTableActionErrors(['capability' => 'required', 'reason' => 'min']);

    Livewire::test(AiSwitchesPage::class)
        ->callTableAction('killSwitch', data: ['capability' => 'telepathy', 'reason' => FTP_REASON])
        ->assertHasTableActionErrors(['capability' => 'in']);

    expect(ftpEvents($this->admin))->toBe([]);
});

it('shows the flags and the AI switches on one screen, as the prototype\'s D13 (issue #1227)', function () {
    ftpOwner(fn () => DB::update("UPDATE ai.capability_switches SET enabled = true WHERE capability = 'spam' AND locale IN ('am', 'en')"));
    [$flags, $flagsOn, $switches, $switchesOn] = ftpOwner(fn () => [
        (int) DB::scalar('SELECT count(*) FROM config.feature_flags'),
        (int) DB::scalar('SELECT count(*) FROM config.feature_flags WHERE enabled'),
        (int) DB::scalar('SELECT count(*) FROM ai.capability_switches'),
        (int) DB::scalar('SELECT count(*) FROM ai.capability_switches WHERE enabled'),
    ]);
    $this->actingAs($this->admin);

    $summary = (new FeatureFlagsPage)->summary();
    $byCapability = array_column($summary['capabilities'], null, 'capability');
    expect($summary)->toMatchArray(['flags_on' => $flagsOn, 'flags' => $flags, 'switches_on' => $switchesOn, 'switches' => $switches])
        ->and($switchesOn)->toBeGreaterThanOrEqual(2)
        ->and(array_keys($byCapability))->toEqualCanonicalizing(array_values(array_unique(array_column((new AiSwitchesPage)->rows(), 'capability'))))
        ->and($byCapability['spam']['on'])->toEqualCanonicalizing(['Amharic', 'English'])
        ->and($byCapability['spam']['all'])->toBe(4);

    Livewire::test(FeatureFlagsPage::class)
        ->assertSee($flagsOn.' of '.$flags.' flags on')
        ->assertSee($switchesOn.' of '.$switches.' AI switches on')
        ->assertSeeInOrder(['AI switches', 'spam', 'On in '])
        ->assertSee('Open AI switches');
});
