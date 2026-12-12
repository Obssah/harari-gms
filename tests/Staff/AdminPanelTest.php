<?php

use App\Filament\Admin\Pages\HotlineNumbers;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The admin panel at /admin (ADR-0022; staff-console-map.md D16; issue
| #406) and its first page, the hotline numbers (Q160). Fixtures by the
| test superuser; the site itself as gms_staff. Synthetic people only.
*/

const ADP_REASON = 'Synthetic: the client confirmed the number by letter.';

/** A staff member with MFA set up and, if given, one regional role. */
function adpStaff(string $email, ?string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-adp';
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

function adpCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

/** @return array<string, array{number: string, confirmed: bool, shown: bool}> */
function adpRows(): array
{
    DB::statement('RESET ROLE');
    $rows = collect(DB::select('SELECT kind, number, confirmed, shown FROM config.hotlines'))
        ->mapWithKeys(fn (object $r) => [$r->kind => ['number' => $r->number, 'confirmed' => $r->confirmed, 'shown' => $r->shown]])->all();
    DB::statement('SET ROLE gms_staff');

    return $rows;
}

/** @return list<string> the audit actions recorded for $user, oldest first */
function adpEvents(StaffUser $user): array
{
    DB::statement('RESET ROLE');
    $actions = array_map(fn (object $r): string => $r->action, DB::select('SELECT action FROM audit.events WHERE actor_ref = ? ORDER BY id', [$user->id]));
    DB::statement('SET ROLE gms_staff');

    return $actions;
}

/**
 * The titles of every notification sent so far, in order, pulled the way
 * Filament's assertNotified pulls them, so one check sees them all.
 *
 * @return list<string>
 */
function adpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Adp');
    $this->approver = $this->staff('Approver Adp');
    $this->admin = adpStaff('admin.adp@gms.invalid', 'administrator');
    $this->officer = adpStaff('officer.adp@gms.invalid', 'case_officer');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

it('lets administrators into the admin panel, and not case roles or a locked account', function () {
    DB::statement('RESET ROLE');
    $locked = adpStaff('locked.adp@gms.invalid', null);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'administrator', 'region', ?, ?)",
        [$locked->id, $this->granter, $this->approver],
    );
    DB::update('UPDATE access.staff_users SET locked_at = now() WHERE id = ?', [$locked->id]);
    DB::statement('SET ROLE gms_staff');

    $admin = Filament::getPanel('admin');
    $staff = Filament::getPanel('staff');

    expect($this->admin->canAccessPanel($admin))->toBeTrue()
        ->and($this->admin->canAccessPanel($staff))->toBeTrue()
        ->and($this->officer->canAccessPanel($admin))->toBeFalse()
        ->and($this->officer->canAccessPanel($staff))->toBeTrue()
        ->and($locked->refresh()->canAccessPanel($admin))->toBeFalse();
});

it('serves the hotline page at /admin/hotlines to an administrator only', function () {
    StaffSession::start(session()->driver());
    $this->actingAs($this->admin)->get('/admin/hotlines')->assertOk()->assertSee('Hotline and emergency numbers');
    $this->actingAs($this->officer)->get('/admin/hotlines')->assertForbidden();
});

it('lists the four lines, the GMS hotline without a number until one is set', function () {
    $this->actingAs($this->admin);

    Livewire::test(HotlineNumbers::class)
        ->assertOk()
        ->assertCanSeeTableRecords(['police', 'ambulance', 'fire', 'gms'])
        ->assertSee('991')
        ->assertSee('Not set');

    expect((new HotlineNumbers)->rows()['gms'])->toBe([
        'kind' => 'gms', 'line' => __('api.hotline.gms'), 'number' => null, 'emergency' => false,
        'confirmed' => false, 'shown' => false, 'changed_by_name' => null, 'changed_at' => null,
    ])->and((new HotlineNumbers)->rows()['police']['emergency'])->toBeTrue();
});

it('refuses the page to staff who do not administer', function () {
    $this->actingAs($this->officer);

    expect(HotlineNumbers::canAccess())->toBeFalse();
    Livewire::test(HotlineNumbers::class)->assertForbidden();
});

it('changes a number with a reason and a fresh code, audited as a step-up and a change', function () {
    $this->actingAs($this->admin);

    Livewire::test(HotlineNumbers::class)
        ->callTableAction('change', 'gms', [
            'number' => '6060', 'confirmed' => true, 'shown' => true,
            'reason' => ADP_REASON, 'step_up_code' => adpCode($this->admin),
        ])
        ->assertHasNoTableActionErrors();

    expect(adpNotices())->toBe(['Saved'])
        ->and(adpRows()['gms'])->toBe(['number' => '6060', 'confirmed' => true, 'shown' => true])
        ->and(adpEvents($this->admin))->toContain('auth.step_up')->toContain('config.hotline_changed');
});

it('refuses a wrong code: nothing changes and the failure is audited', function () {
    $this->actingAs($this->admin);
    $wrong = adpCode($this->admin) === '000000' ? '111111' : '000000';

    Livewire::test(HotlineNumbers::class)
        ->callTableAction('change', 'police', [
            'number' => '112', 'confirmed' => true, 'shown' => true,
            'reason' => ADP_REASON, 'step_up_code' => $wrong,
        ]);

    expect(adpNotices())->toBe(['That code is not right. Try the newest code.'])
        ->and(adpRows()['police'])->toBe(['number' => '991', 'confirmed' => false, 'shown' => true])
        ->and(adpEvents($this->admin))->toBe(['auth.step_up_failed']);
});

it('checks the form before asking for the step-up', function () {
    $this->actingAs($this->admin);

    Livewire::test(HotlineNumbers::class)
        ->callTableAction('change', 'police', [
            'number' => 'nine-nine-one', 'confirmed' => true, 'shown' => true,
            'reason' => 'too short', 'step_up_code' => '12345',
        ])
        ->assertHasTableActionErrors(['number' => 'regex', 'reason' => 'min', 'step_up_code' => 'regex']);

    Livewire::test(HotlineNumbers::class)
        ->callTableAction('change', 'police', ['number' => '', 'reason' => '', 'step_up_code' => ''])
        ->assertHasTableActionErrors(['number' => 'required', 'reason' => 'required', 'step_up_code' => 'required']);

    expect(adpRows()['police'])->toBe(['number' => '991', 'confirmed' => false, 'shown' => true])
        ->and(adpEvents($this->admin))->toBe([]);
});

it('shows the database refusal of a number it will not keep, and changes nothing', function () {
    $this->actingAs($this->admin);

    Livewire::test(HotlineNumbers::class)
        ->callTableAction('change', 'fire', [
            'number' => '12', 'confirmed' => true, 'shown' => true,
            'reason' => ADP_REASON, 'step_up_code' => adpCode($this->admin),
        ]);

    expect(adpNotices())->toBe(['Not changed'])
        ->and(adpRows()['fire'])->toBe(['number' => '939', 'confirmed' => false, 'shown' => true])
        ->and(adpEvents($this->admin))->not->toContain('config.hotline_changed');
});

it('says so when the change would leave the line as it is', function () {
    $this->actingAs($this->admin);

    Livewire::test(HotlineNumbers::class)
        ->callTableAction('change', 'ambulance', [
            'number' => '907', 'confirmed' => false, 'shown' => true,
            'reason' => ADP_REASON, 'step_up_code' => adpCode($this->admin),
        ]);

    expect(adpNotices())->toBe(['Nothing changed'])
        ->and(adpRows()['ambulance'])->toBe(['number' => '907', 'confirmed' => false, 'shown' => true]);
});
