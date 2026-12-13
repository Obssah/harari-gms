<?php

use App\Filament\Admin\Pages\FactorResetsPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The sign-in resets page (ADR-0034; Q229; issue #803), over
| StaffFactorResets: one administrator asks to reset a staff member who
| lost their authenticator, a second approves or rejects it, each with a
| fresh authenticator code. Fixtures by the test superuser; the site itself
| as gms_staff. Synthetic names and addresses only.
*/

const FRP_REASON = 'Synthetic: lost the phone with the authenticator.';

/** @param  list<string>  $roles */
function frpStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-frp';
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

function frpCode(StaffUser $user): string
{
    // Each step-up in a test stands for a fresh code, so forget the last one taken.
    Cache::flush();

    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

function frpWrongCode(StaffUser $user): string
{
    return frpCode($user) === '000000' ? '111111' : '000000';
}

/** @return list<string> the titles of every notification sent so far */
function frpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function frpOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<array<string, mixed>> every reset, oldest first, with the person's credentials */
function frpResets(): array
{
    return frpOwner(fn (): array => array_map(fn (object $r): array => (array) $r, DB::select(
        'SELECT f.id, f.staff_user_id, f.reason, f.requested_by, f.decision, f.decided_by, f.decision_reason,
                s.password_hash, s.app_authentication_secret_enc,
                (SELECT count(*) FROM access.staff_invitations i WHERE i.factor_reset_id = f.id) AS invitations
         FROM access.factor_resets f JOIN access.staff_users s ON s.id = f.staff_user_id ORDER BY f.requested_at',
    )));
}

function frpAsk(StaffUser $admin, StaffUser $person): string
{
    test()->actingAs($admin);
    Livewire::test(FactorResetsPage::class)
        ->callAction('requestReset', data: ['staff_user_id' => $person->id, 'reason' => FRP_REASON, 'step_up_code' => frpCode($admin)])
        ->assertHasNoActionErrors();

    return (string) frpResets()[0]['id'];
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Frp');
    $this->approver = $this->staff('Approver Frp');
    $this->admin = frpStaff('admin.frp@gms.invalid', ['administrator']);
    $this->second = frpStaff('second.frp@gms.invalid', ['administrator']);
    $this->officer = frpStaff('officer.frp@gms.invalid', ['case_officer']);
    $this->head = frpStaff('head.frp@gms.invalid', ['grievance_office_head']);
    $this->third = frpStaff('third.frp@gms.invalid', ['administrator']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('serves the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/sign-in-resets')->assertOk()
        ->assertSee('Sign-in resets')
        ->assertSee('No reset has been asked for yet.');
});

it('refuses the page over HTTP to the Grievance Office head', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->head)->get('/admin/sign-in-resets')->assertForbidden();
});

it('records a request with a reason and a code, and lists it pending', function () {
    frpAsk($this->admin, $this->officer);
    $reset = frpResets()[0];

    expect(frpNotices())->toBe(['Saved'])
        ->and([$reset['staff_user_id'], $reset['reason'], $reset['requested_by'], $reset['decision']])
        ->toBe([$this->officer->id, FRP_REASON, $this->admin->id, null]);
    Livewire::test(FactorResetsPage::class)
        ->assertSee('Staff officer.frp@gms.invalid')
        ->assertSee('Pending');
});

it('checks the form, and changes nothing on a wrong code or for one\'s own account', function () {
    $this->actingAs($this->admin);

    Livewire::test(FactorResetsPage::class)
        ->callAction('requestReset', data: ['staff_user_id' => null, 'reason' => 'short', 'step_up_code' => ''])
        ->assertHasActionErrors(['staff_user_id' => 'required', 'reason' => 'min', 'step_up_code' => 'required']);
    Livewire::test(FactorResetsPage::class)
        ->callAction('requestReset', data: ['staff_user_id' => $this->officer->id, 'reason' => FRP_REASON, 'step_up_code' => frpWrongCode($this->admin)]);
    expect(frpNotices())->toBe(['That code is not right. Try the newest code.']);

    Livewire::test(FactorResetsPage::class)
        ->callAction('requestReset', data: ['staff_user_id' => $this->admin->id, 'reason' => FRP_REASON, 'step_up_code' => frpCode($this->admin)]);

    expect(frpNotices())->not->toContain('Saved')
        ->and(frpResets())->toBe([]);
});

it('lets a second administrator approve, never the one who asked, and clears the sign-in without showing the link', function () {
    $id = frpAsk($this->admin, $this->officer);
    Livewire::test(FactorResetsPage::class)
        ->assertTableActionHidden('approve', $id)
        ->assertTableActionHidden('reject', $id);

    $this->actingAs($this->second);
    Livewire::test(FactorResetsPage::class)
        ->assertTableActionVisible('reject', $id)
        ->callTableAction('approve', $id, ['step_up_code' => frpCode($this->second)])
        ->assertHasNoTableActionErrors();
    Livewire::test(FactorResetsPage::class)
        ->assertTableActionHidden('approve', $id)
        ->assertSee('Approved')
        ->assertDontSee('/invitation/');
    $reset = frpResets()[0];

    expect(frpNotices())->toBe(['Saved', 'Saved'])
        ->and([$reset['decision'], $reset['decided_by'], $reset['password_hash'], $reset['app_authentication_secret_enc'], $reset['invitations']])
        ->toBe(['approved', $this->second->id, null, null, 1]);
});

it('hides the decision from the administrator who is the person to reset', function () {
    $id = frpAsk($this->admin, $this->second);

    $this->actingAs($this->second);
    Livewire::test(FactorResetsPage::class)
        ->assertTableActionHidden('approve', $id)
        ->assertTableActionHidden('reject', $id);
});

it('rejects only with a reason and leaves the sign-in as it was', function () {
    $third = $this->third;
    $id = frpAsk($this->admin, $this->officer);
    $this->actingAs($third);

    Livewire::test(FactorResetsPage::class)
        ->callTableAction('reject', $id, ['reason' => '', 'step_up_code' => ''])
        ->assertHasTableActionErrors(['reason' => 'required', 'step_up_code' => 'required']);
    Livewire::test(FactorResetsPage::class)
        ->callTableAction('reject', $id, ['reason' => 'Synthetic: could not reach the person by telephone.', 'step_up_code' => frpCode($third)])
        ->assertHasNoTableActionErrors();
    Livewire::test(FactorResetsPage::class)->assertSee('Rejected');
    $reset = frpResets()[0];

    expect([$reset['decision'], $reset['decided_by'], $reset['decision_reason'], $reset['password_hash'], $reset['invitations']])
        ->toBe(['rejected', $third->id, 'Synthetic: could not reach the person by telephone.', $this->officer->password_hash, 0])
        ->and(frpNotices())->toBe(['Saved', 'Saved']);
});

it('shows what became of the link, and offers Resend only once it has expired or was not delivered (issue #807)', function () {
    $id = frpAsk($this->admin, $this->officer);
    $this->actingAs($this->second);
    Livewire::test(FactorResetsPage::class)
        ->callTableAction('approve', $id, ['step_up_code' => frpCode($this->second)]);
    Livewire::test(FactorResetsPage::class)
        ->assertSee('Waiting to be sent')
        ->assertTableActionHidden('resend', $id);

    frpOwner(fn () => DB::update(
        "UPDATE access.staff_invitations SET created_at = created_at - interval '25 hours', expires_at = expires_at - interval '25 hours'
          WHERE factor_reset_id = ?",
        [$id],
    ));
    $this->actingAs($this->admin);
    Livewire::test(FactorResetsPage::class)
        ->assertSee('Expired')
        ->assertTableActionVisible('resend', $id)
        ->callTableAction('resend', $id, ['step_up_code' => frpWrongCode($this->admin)]);
    expect(frpResets()[0]['invitations'])->toBe(1);

    Livewire::test(FactorResetsPage::class)
        ->callTableAction('resend', $id, ['step_up_code' => frpCode($this->admin)])
        ->assertHasNoTableActionErrors();
    Livewire::test(FactorResetsPage::class)
        ->assertSee('Waiting to be sent')
        ->assertTableActionHidden('resend', $id)
        ->assertDontSee('/invitation/');

    expect(frpNotices())->toBe(['Saved', 'Saved', 'That code is not right. Try the newest code.', 'Saved'])
        ->and(frpResets()[0]['invitations'])->toBe(2);
});
