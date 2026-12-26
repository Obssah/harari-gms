<?php

use App\Filament\Admin\Pages\ChannelSettingsPage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| D16 Channels in the admin panel (staff-console-map.md §5; Q100; issue
| #408). Fixtures by the test superuser; the site itself as gms_staff.
| Synthetic people and numbers only.
*/

const CHP_REASON = 'Synthetic: the aggregator reported a fault.';

function chpStaff(string $email, ?string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-chp';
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

function chpCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

function chpWrongCode(StaffUser $user): string
{
    return chpCode($user) === '000000' ? '111111' : '000000';
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function chpOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return array<string, array{paused: bool, sender: ?string, code: ?string}> */
function chpSettings(): array
{
    return chpOwner(fn () => collect(DB::select('SELECT channel, paused, sms_sender_id, sms_short_code FROM config.channel_settings'))
        ->mapWithKeys(fn (object $r) => [$r->channel => ['paused' => $r->paused, 'sender' => $r->sms_sender_id, 'code' => $r->sms_short_code]])->all());
}

/** @return list<string> the audit actions recorded for $user, oldest first */
function chpEvents(StaffUser $user): array
{
    return chpOwner(fn () => array_map(fn (object $r): string => $r->action, DB::select('SELECT action FROM audit.events WHERE actor_ref = ? ORDER BY id', [$user->id])));
}

/**
 * The titles of every notification sent so far, in order, pulled the way
 * Filament's assertNotified pulls them, so one check sees them all.
 *
 * @return list<string>
 */
function chpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Chp');
    $this->approver = $this->staff('Approver Chp');
    $this->admin = chpStaff('admin.chp@gms.invalid', 'administrator');
    $this->officer = chpStaff('officer.chp@gms.invalid', 'case_officer');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

it('lists SMS and email for administrators only', function () {
    $this->actingAs($this->admin);

    Livewire::test(ChannelSettingsPage::class)
        ->assertOk()
        ->assertCanSeeTableRecords(['sms', 'email'])
        ->assertTableActionVisible('pause', 'sms')
        ->assertTableActionHidden('resume', 'sms')
        ->assertTableActionVisible('smsSender', 'sms')
        ->assertTableActionHidden('smsSender', 'email');

    expect(array_keys((new ChannelSettingsPage)->rows()))->toBe(['sms', 'email'])
        ->and((new ChannelSettingsPage)->rows()['email']['name'])->toBe('Email');

    $this->actingAs($this->officer);
    expect(ChannelSettingsPage::canAccess())->toBeFalse();
    Livewire::test(ChannelSettingsPage::class)->assertForbidden();
});

it('pauses a channel at once with a reason and no code', function () {
    $this->actingAs($this->admin);

    Livewire::test(ChannelSettingsPage::class)
        ->callTableAction('pause', 'email', ['reason' => CHP_REASON])
        ->assertHasNoTableActionErrors();

    expect(chpNotices())->toBe(['Saved']);

    Livewire::test(ChannelSettingsPage::class)
        ->assertTableActionHidden('pause', 'email')
        ->assertTableActionVisible('resume', 'email');

    expect(chpSettings()['email']['paused'])->toBeTrue()
        ->and(chpSettings()['sms']['paused'])->toBeFalse()
        ->and(chpEvents($this->admin))->toBe(['config.channel_paused']);
});

it('wants a reason to pause', function () {
    $this->actingAs($this->admin);

    Livewire::test(ChannelSettingsPage::class)
        ->callTableAction('pause', 'sms', ['reason' => 'too short'])
        ->assertHasTableActionErrors(['reason' => 'min']);

    expect(chpSettings()['sms']['paused'])->toBeFalse()
        ->and(chpEvents($this->admin))->toBe([]);
});

it('resumes a channel only with a fresh code', function () {
    chpOwner(fn () => DB::update("UPDATE config.channel_settings SET paused = true WHERE channel = 'sms'"));
    $this->actingAs($this->admin);

    Livewire::test(ChannelSettingsPage::class)
        ->callTableAction('resume', 'sms', ['reason' => CHP_REASON, 'step_up_code' => chpWrongCode($this->admin)]);

    expect(chpNotices())->toBe(['That code is not right. Try the newest code.'])
        ->and(chpSettings()['sms']['paused'])->toBeTrue()
        ->and(chpEvents($this->admin))->toBe(['auth.step_up_failed']);

    Livewire::test(ChannelSettingsPage::class)
        ->callTableAction('resume', 'sms', ['reason' => CHP_REASON, 'step_up_code' => chpCode($this->admin)])
        ->assertHasNoTableActionErrors();

    expect(chpNotices())->toBe(['Saved'])
        ->and(chpSettings()['sms']['paused'])->toBeFalse()
        ->and(chpEvents($this->admin))->toBe(['auth.step_up_failed', 'auth.step_up', 'config.channel_resumed']);
});

it('sets the SMS sender ID and short code with a fresh code', function () {
    $this->actingAs($this->admin);

    Livewire::test(ChannelSettingsPage::class)
        ->callTableAction('smsSender', 'sms', [
            'sender_id' => ' HarariGMS ', 'short_code' => '6060',
            'reason' => CHP_REASON, 'step_up_code' => chpCode($this->admin),
        ])
        ->assertHasNoTableActionErrors();

    expect(chpNotices())->toBe(['Saved'])
        ->and(chpSettings()['sms'])->toBe(['paused' => false, 'sender' => 'HarariGMS', 'code' => '6060'])
        ->and(chpEvents($this->admin))->toBe(['auth.step_up', 'config.channel_sms_sender_changed']);
});

it('clears the sender ID and short code when they are left empty', function () {
    chpOwner(fn () => DB::update("UPDATE config.channel_settings SET sms_sender_id = 'HarariGMS', sms_short_code = '6060' WHERE channel = 'sms'"));
    $this->actingAs($this->admin);

    Livewire::test(ChannelSettingsPage::class)
        ->mountTableAction('smsSender', 'sms')
        ->assertTableActionDataSet(['sender_id' => 'HarariGMS', 'short_code' => '6060']);

    Livewire::test(ChannelSettingsPage::class)
        ->callTableAction('smsSender', 'sms', [
            'sender_id' => '', 'short_code' => '  ',
            'reason' => CHP_REASON, 'step_up_code' => chpCode($this->admin),
        ]);

    expect(chpNotices())->toBe(['Saved'])
        ->and(chpSettings()['sms'])->toBe(['paused' => false, 'sender' => null, 'code' => null]);
});

it('shows the database refusal of a sender ID it will not keep, and changes nothing', function () {
    $this->actingAs($this->admin);

    Livewire::test(ChannelSettingsPage::class)
        ->callTableAction('smsSender', 'sms', [
            'sender_id' => '12345', 'short_code' => '',
            'reason' => CHP_REASON, 'step_up_code' => chpCode($this->admin),
        ]);

    expect(chpNotices())->toBe(['Not changed'])
        ->and(chpSettings()['sms'])->toBe(['paused' => false, 'sender' => null, 'code' => null])
        ->and(chpEvents($this->admin))->not->toContain('config.channel_sms_sender_changed');
});

it('checks the short code and the code field before asking for the step-up', function () {
    $this->actingAs($this->admin);

    Livewire::test(ChannelSettingsPage::class)
        ->callTableAction('smsSender', 'sms', [
            'sender_id' => 'HarariGMS', 'short_code' => '60a0',
            'reason' => CHP_REASON, 'step_up_code' => '',
        ])
        ->assertHasTableActionErrors(['short_code' => 'regex', 'step_up_code' => 'required']);

    expect(chpEvents($this->admin))->toBe([]);
});

it('shows a card for SMS, Telegram and email, as the prototype\'s D16 (issue #1227)', function () {
    $this->actingAs($this->admin);

    $cards = array_column((new ChannelSettingsPage)->channelCards(), null, 'name');
    expect(array_keys($cards))->toBe(['SMS', 'Email', 'Telegram'])
        ->and($cards['SMS'])->toBe(['name' => 'SMS', 'status' => 'Sending', 'color' => 'success', 'facts' => ['Sender ID' => 'Not set', 'Short code' => 'Not set', 'Last changed' => 'Never']])
        ->and($cards['Email'])->toBe(['name' => 'Email', 'status' => 'Sending', 'color' => 'success', 'facts' => ['Last changed' => 'Never']])
        ->and($cards['Telegram'])->toBe(['name' => 'Telegram', 'status' => 'Off', 'color' => 'gray', 'facts' => ['Flag' => 'channel.telegram', 'Turned on by' => 'A reviewed migration only: the bot sends data abroad']]);

    Livewire::test(ChannelSettingsPage::class)
        ->assertSeeInOrder(['SMS', 'Sending', 'Sender ID', 'Not set', 'Email', 'Telegram', 'Off', 'channel.telegram', 'USSD is out of scope: it is not offered.'])
        ->callTableAction('pause', 'sms', ['reason' => CHP_REASON]);

    $sms = array_column((new ChannelSettingsPage)->channelCards(), null, 'name')['SMS'];
    expect($sms['status'])->toBe('Paused')
        ->and($sms['color'])->toBe('warning')
        ->and($sms['facts']['Last changed'])->toEndWith('by Staff admin.chp@gms.invalid');
});
