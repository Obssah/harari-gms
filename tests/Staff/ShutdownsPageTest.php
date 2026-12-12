<?php

use App\Actions\Sla\DeclareShutdown;
use App\Domain\Sla\ShutdownRefused;
use App\Filament\Admin\Pages\ShutdownsPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D05 shutdowns page (issue #416; sla-escalation.md §7; staff-console-
| map.md §5, §7), over ListShutdowns, DeclareShutdown and EndShutdown
| (#248). Fixtures by the test superuser; the site itself as gms_staff.
| Synthetic people only.
*/

const SDP_REASON = 'Synthetic: the regional network is down in every woreda.';

/** @param  list<string>  $roles */
function sdpStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-sdp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
    }

    return $user->refresh();
}

function sdpCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

function sdpWrongCode(StaffUser $user): string
{
    return sdpCode($user) === '000000' ? '111111' : '000000';
}

/**
 * The titles of every notification sent so far, in order.
 *
 * @return list<string>
 */
function sdpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** @return list<object{id: string, kind: string, started_at: string, backdated: bool, declared_by: string, ended_at: ?string, ended_by: ?string, end_reason: ?string}> */
function sdpShutdowns(): array
{
    DB::statement('RESET ROLE');

    try {
        /** @var list<object{id: string, kind: string, started_at: string, backdated: bool, declared_by: string, ended_at: ?string, ended_by: ?string, end_reason: ?string}> */
        return DB::select('SELECT id, kind, started_at, backdated, declared_by, ended_at, ended_by, end_reason FROM sla.shutdown_declarations ORDER BY started_at');
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** A picker value as a person types it: $hours ago, in Addis Ababa time, to the minute. */
function sdpAgo(int $hours): string
{
    return CarbonImmutable::now(EthiopianCalendar::timezone())->subHours($hours)->startOfMinute()->format('Y-m-d H:i:s');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sdp');
    $this->approver = $this->staff('Approver Sdp');
    $this->head = sdpStaff('head.sdp@gms.invalid', ['grievance_office_head']);
    $this->deputy = sdpStaff('deputy.sdp@gms.invalid', ['shutdown_deputy']);
    $this->admin = sdpStaff('admin.sdp@gms.invalid', ['administrator']);
    $this->owner = sdpStaff('owner.sdp@gms.invalid', ['content_owner']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

it('lets only the Grievance Office head and the shutdown deputy open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return ShutdownsPage::canAccess();
    })->call($this);

    expect([$who($this->head), $who($this->deputy), $who($this->admin), $who($this->owner)])->toBe([true, true, false, false]);
});

it('serves the page over HTTP to the head', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->head)->get('/admin/shutdowns')->assertOk()->assertSee('No shutdown has been declared.');
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/shutdowns')->assertForbidden();
});

it('declares a backdated shutdown with a code, shows it open, and hides Declare while it is', function () {
    $start = sdpAgo(5);
    $this->actingAs($this->head);

    Livewire::test(ShutdownsPage::class)
        ->callAction('declare', data: ['kind' => 'internet', 'started_at' => $start, 'reason' => SDP_REASON, 'step_up_code' => sdpCode($this->head)])
        ->assertHasNoActionErrors();
    $rows = sdpShutdowns();

    expect(sdpNotices())->toBe(['Saved'])
        ->and(count($rows))->toBe(1)
        ->and([$rows[0]->kind, $rows[0]->backdated, $rows[0]->declared_by, $rows[0]->ended_at])->toBe(['internet', true, $this->head->id, null])
        ->and(CarbonImmutable::parse($rows[0]->started_at)->equalTo(CarbonImmutable::parse($start, EthiopianCalendar::timezone())))->toBeTrue();
    Livewire::test(ShutdownsPage::class)
        ->assertSee(SDP_REASON)
        ->assertSee(substr($start, 0, 16))
        ->assertActionHidden('declare')
        ->assertTableActionVisible('end', $rows[0]->id);
});

it('lets the deputy end the open shutdown with a code', function () {
    $this->actingAs($this->head);
    Livewire::test(ShutdownsPage::class)
        ->callAction('declare', data: ['kind' => 'sms', 'started_at' => sdpAgo(3), 'reason' => SDP_REASON, 'step_up_code' => sdpCode($this->head)]);
    $id = sdpShutdowns()[0]->id;

    $this->actingAs($this->deputy);
    Livewire::test(ShutdownsPage::class)
        ->callTableAction('end', $id, ['ended_at' => $end = sdpAgo(2), 'reason' => 'Synthetic: the network is back everywhere.', 'step_up_code' => sdpCode($this->deputy)])
        ->assertHasNoTableActionErrors();
    $row = sdpShutdowns()[0];

    expect(sdpNotices())->toBe(['Saved', 'Saved'])
        ->and([$row->ended_by, $row->end_reason])->toBe([$this->deputy->id, 'Synthetic: the network is back everywhere.'])
        ->and(CarbonImmutable::parse((string) $row->ended_at)->equalTo(CarbonImmutable::parse($end, EthiopianCalendar::timezone())))->toBeTrue();
    Livewire::test(ShutdownsPage::class)
        ->assertActionVisible('declare')
        ->assertTableActionHidden('end', $id)
        ->assertSee('Staff deputy.sdp@gms.invalid');
});

it('changes nothing on a wrong code, and keeps the dialog open', function () {
    $this->actingAs($this->head);

    Livewire::test(ShutdownsPage::class)
        ->callAction('declare', data: ['kind' => 'both', 'reason' => SDP_REASON, 'step_up_code' => sdpWrongCode($this->head)])
        ->assertActionMounted('declare');

    expect(sdpNotices())->toBe(['That code is not right. Try the newest code.'])
        ->and(sdpShutdowns())->toBe([]);
});

it('refuses a start more than 72 hours back, and checks the form', function () {
    $this->actingAs($this->head);

    Livewire::test(ShutdownsPage::class)
        ->callAction('declare', data: ['kind' => 'internet', 'started_at' => sdpAgo(80), 'reason' => SDP_REASON, 'step_up_code' => sdpCode($this->head)])
        ->assertActionMounted('declare');
    Livewire::test(ShutdownsPage::class)
        ->callAction('declare', data: ['kind' => '', 'reason' => 'short', 'step_up_code' => ''])
        ->assertHasActionErrors(['kind' => 'required', 'reason' => 'min', 'step_up_code' => 'required']);

    expect(sdpNotices())->toBe(['Not changed'])
        ->and(sdpShutdowns())->toBe([]);
});

it('will not end a shutdown that was ended on another screen', function () {
    DB::statement('RESET ROLE');
    $other = sdpStaff('deputy2.sdp@gms.invalid', ['shutdown_deputy']);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->head);
    Livewire::test(ShutdownsPage::class)
        ->callAction('declare', data: ['kind' => 'internet', 'started_at' => sdpAgo(1), 'reason' => SDP_REASON, 'step_up_code' => sdpCode($this->head)]);
    $id = sdpShutdowns()[0]->id;
    $page = Livewire::test(ShutdownsPage::class)->mountTableAction('end', $id);

    $this->actingAs($this->deputy);
    Livewire::test(ShutdownsPage::class)
        ->callTableAction('end', $id, ['reason' => 'Synthetic: ended on another screen.', 'step_up_code' => sdpCode($this->deputy)]);
    $this->actingAs($other);
    $page->setTableActionData(['reason' => 'Synthetic: the network is back everywhere.', 'step_up_code' => sdpCode($other)])
        ->callMountedTableAction();

    expect(sdpNotices())->toBe(['Saved', 'Saved'])
        ->and(sdpShutdowns()[0]->end_reason)->toBe('Synthetic: ended on another screen.');
});

it('says Not changed with the reason when the shutdown functions refuse, and keeps the dialog open', function () {
    app()->bind(DeclareShutdown::class, fn () => throw new ShutdownRefused('Only the Grievance Office head or a named deputy declares or ends a shutdown.'));
    $this->actingAs($this->head);

    Livewire::test(ShutdownsPage::class)
        ->callAction('declare', data: ['kind' => 'internet', 'reason' => SDP_REASON, 'step_up_code' => sdpCode($this->head)])
        ->assertActionMounted('declare');

    expect(sdpNotices())->toBe(['Not changed'])
        ->and(sdpShutdowns())->toBe([]);
});
