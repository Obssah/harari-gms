<?php

use App\Filament\Admin\Pages\AccountRequestsPage;
use App\Filament\Admin\Pages\JoinersLeaversPage;
use App\Filament\Admin\Pages\StaffAccountsPage;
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
| The account requests page (ADR-0033; Q224; issue #793), over
| StaffAccountRequests: one administrator asks for a staff account, a
| second approves or rejects it, each with a fresh authenticator code.
| Fixtures by the test superuser; the site itself as gms_staff. Synthetic
| names and addresses only.
*/

const ARQ_REASON = 'Synthetic: joins the complaints desk of the office.';

const ARQ_EMAIL = 'joining.arq@gms.invalid';

/** @param  list<string>  $roles */
function arqStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-arq';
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

function arqCode(StaffUser $user): string
{
    // Each step-up in a test stands for a fresh code, so forget the last one taken.
    Cache::flush();

    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

function arqWrongCode(StaffUser $user): string
{
    return arqCode($user) === '000000' ? '111111' : '000000';
}

/** @return list<string> the titles of every notification sent so far */
function arqNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function arqOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<array<string, mixed>> every account request, oldest first */
function arqRequests(): array
{
    return arqOwner(fn (): array => array_map(fn (object $r): array => (array) $r, DB::select(
        'SELECT r.id, r.name, r.email, r.reason, r.requested_by, r.decision, r.decided_by, r.decision_reason, r.staff_user_id,
                s.password_hash, (SELECT count(*) FROM access.staff_invitations i WHERE i.staff_user_id = r.staff_user_id) AS invitations
         FROM access.account_requests r LEFT JOIN access.staff_users s ON s.id = r.staff_user_id ORDER BY r.requested_at',
    )));
}

function arqAsk(StaffUser $admin, string $email = ARQ_EMAIL): string
{
    test()->actingAs($admin);
    Livewire::test(AccountRequestsPage::class)
        ->callAction('requestAccount', data: [
            'name' => 'Synthetic Joining Officer', 'email' => $email, 'reason' => ARQ_REASON, 'step_up_code' => arqCode($admin),
        ])
        ->assertHasNoActionErrors();

    return (string) arqRequests()[0]['id'];
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Arq');
    $this->approver = $this->staff('Approver Arq');
    $this->admin = arqStaff('admin.arq@gms.invalid', ['administrator']);
    $this->second = arqStaff('second.arq@gms.invalid', ['administrator']);
    $this->head = arqStaff('head.arq@gms.invalid', ['grievance_office_head']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('serves the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/account-requests')->assertOk()
        ->assertSee('Account requests')
        ->assertSee('No account has been asked for yet.');
});

it('refuses the page over HTTP to the Grievance Office head', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->head)->get('/admin/account-requests')->assertForbidden();
});

it('records a request with a reason and a code, and lists it pending', function () {
    arqAsk($this->admin);
    $request = arqRequests()[0];

    expect(arqNotices())->toBe(['Saved'])
        ->and([$request['name'], $request['email'], $request['reason'], $request['requested_by'], $request['decision'], $request['staff_user_id']])
        ->toBe(['Synthetic Joining Officer', ARQ_EMAIL, ARQ_REASON, $this->admin->id, null, null]);
    Livewire::test(AccountRequestsPage::class)
        ->assertSee(ARQ_EMAIL)
        ->assertSee('Pending')
        ->assertSee('Staff admin.arq@gms.invalid');
});

it('checks the form and changes nothing on a wrong code or an address that has an account', function () {
    $this->actingAs($this->admin);

    Livewire::test(AccountRequestsPage::class)
        ->callAction('requestAccount', data: ['name' => '', 'email' => 'not an address', 'reason' => 'short', 'step_up_code' => ''])
        ->assertHasActionErrors(['name' => 'required', 'email' => 'email', 'reason' => 'min', 'step_up_code' => 'required']);
    Livewire::test(AccountRequestsPage::class)
        ->callAction('requestAccount', data: [
            'name' => 'Synthetic Joining Officer', 'email' => ARQ_EMAIL, 'reason' => ARQ_REASON, 'step_up_code' => arqWrongCode($this->admin),
        ]);
    expect(arqNotices())->toBe(['That code is not right. Try the newest code.']);

    Livewire::test(AccountRequestsPage::class)
        ->callAction('requestAccount', data: [
            'name' => 'Synthetic Second Officer', 'email' => 'second.arq@gms.invalid', 'reason' => ARQ_REASON, 'step_up_code' => arqCode($this->admin),
        ]);

    expect(arqNotices())->not->toContain('Saved')
        ->and(arqRequests())->toBe([]);
});

it('lets a second administrator approve, never the one who asked, and makes the account with no password and an invitation', function () {
    $id = arqAsk($this->admin);
    Livewire::test(AccountRequestsPage::class)
        ->assertTableActionHidden('approve', $id)
        ->assertTableActionHidden('reject', $id);

    $this->actingAs($this->second);
    Livewire::test(AccountRequestsPage::class)
        ->assertTableActionVisible('reject', $id)
        ->callTableAction('approve', $id, ['step_up_code' => arqCode($this->second)])
        ->assertHasNoTableActionErrors();
    Livewire::test(AccountRequestsPage::class)
        ->assertTableActionHidden('approve', $id)
        ->assertSee('Approved')
        ->assertDontSee('/invitation/');
    $request = arqRequests()[0];

    expect(arqNotices())->toBe(['Saved', 'Saved'])
        ->and([$request['decision'], $request['decided_by'], $request['decision_reason'], $request['password_hash'], $request['invitations']])
        ->toBe(['approved', $this->second->id, null, null, 1])
        ->and($request['staff_user_id'])->not->toBeNull();
});

it('rejects only with a reason, makes no account, and shows the database refusing a request decided meanwhile', function () {
    $id = arqAsk($this->admin);
    $this->actingAs($this->second);

    Livewire::test(AccountRequestsPage::class)
        ->callTableAction('reject', $id, ['reason' => '', 'step_up_code' => ''])
        ->assertHasTableActionErrors(['reason' => 'required', 'step_up_code' => 'required']);
    $stale = Livewire::test(AccountRequestsPage::class)->mountTableAction('approve', $id);
    Livewire::test(AccountRequestsPage::class)
        ->callTableAction('reject', $id, ['reason' => 'Synthetic: the office has no opening.', 'step_up_code' => arqCode($this->second)])
        ->assertHasNoTableActionErrors();
    Livewire::test(AccountRequestsPage::class)->assertSee('Rejected');
    $request = arqRequests()[0];

    expect([$request['decision'], $request['decided_by'], $request['decision_reason'], $request['staff_user_id']])
        ->toBe(['rejected', $this->second->id, 'Synthetic: the office has no opening.', null])
        ->and(arqNotices())->toBe(['Saved', 'Saved']);

    $stale->setTableActionData(['step_up_code' => arqCode($this->second)])->callMountedTableAction();
    expect(arqRequests()[0]['decision'])->toBe('rejected')
        ->and(arqRequests()[0]['staff_user_id'])->toBeNull();
});

it('shows what became of the invitation, and offers Resend only once it has expired or was not delivered (Q227)', function () {
    $id = arqAsk($this->admin);
    $this->actingAs($this->second);
    Livewire::test(AccountRequestsPage::class)
        ->callTableAction('approve', $id, ['step_up_code' => arqCode($this->second)]);
    Livewire::test(AccountRequestsPage::class)
        ->assertSee('Waiting to be sent')
        ->assertTableActionHidden('resend', $id);

    arqOwner(fn () => DB::update(
        "UPDATE access.staff_invitations SET created_at = created_at - interval '25 hours', expires_at = expires_at - interval '25 hours'
          WHERE account_request_id = ?",
        [$id],
    ));
    $this->actingAs($this->admin);
    Livewire::test(AccountRequestsPage::class)
        ->assertSee('Expired')
        ->assertTableActionVisible('resend', $id)
        ->callTableAction('resend', $id, ['step_up_code' => arqWrongCode($this->admin)]);
    expect(arqRequests()[0]['invitations'])->toBe(1);

    Livewire::test(AccountRequestsPage::class)
        ->callTableAction('resend', $id, ['step_up_code' => arqCode($this->admin)])
        ->assertHasNoTableActionErrors();
    Livewire::test(AccountRequestsPage::class)
        ->assertSee('Waiting to be sent')
        ->assertTableActionHidden('resend', $id)
        ->assertDontSee('/invitation/');

    expect(arqNotices())->toBe(['Saved', 'Saved', 'That code is not right. Try the newest code.', 'Saved'])
        ->and(arqRequests()[0]['invitations'])->toBe(2);
});

it('shows the people invited and not yet in, and the requests waiting, on Users & roles (D11, issue #1233)', function () {
    $id = arqAsk($this->admin);
    arqAsk($this->admin, 'waiting.arq@gms.invalid');
    $this->actingAs($this->second);
    Livewire::test(AccountRequestsPage::class)->callTableAction('approve', $id, ['step_up_code' => arqCode($this->second)]);

    $summary = (new StaffAccountsPage)->summary();
    expect($summary['pending'])->toBe(1)
        ->and($summary['invited'])->toHaveCount(1)
        ->and($summary['invited'][0])->toMatchArray(['name' => 'Synthetic Joining Officer', 'email' => ARQ_EMAIL, 'state' => 'Invitation waiting to be sent', 'color' => 'gray']);
    Livewire::test(StaffAccountsPage::class)
        ->assertSeeInOrder(['Invited, not in yet', '1 account request waits for a second administrator.', 'Synthetic Joining Officer', 'Invitation waiting to be sent']);

    arqOwner(fn () => DB::update('UPDATE access.staff_invitations SET used_at = now(), wrapped_dek = NULL, contact_enc = NULL, token_enc = NULL WHERE account_request_id = ?', [$id]));
    expect((new StaffAccountsPage)->summary()['invited'])->toBe([]);
    Livewire::test(StaffAccountsPage::class)->assertSee('Everyone invited has joined.');
});

it('lists the joiners, the role changes and the leavers, read only, for administrators (D12, issue #1233)', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return JoinersLeaversPage::canAccess();
    })->call($this);
    expect([$who($this->admin), $who($this->head)])->toBe([true, false])
        ->and(JoinersLeaversPage::getNavigationGroup())->toBe('Organisation')
        ->and(JoinersLeaversPage::getNavigationSort())->toBe(StaffAccountsPage::getNavigationSort() + 1);

    $id = arqAsk($this->admin);
    $this->actingAs($this->second);
    Livewire::test(AccountRequestsPage::class)->callTableAction('approve', $id, ['step_up_code' => arqCode($this->second)]);
    $leaver = arqOwner(fn (): StaffUser => arqStaff('leaver.arq@gms.invalid', ['auditor']));
    $mover = arqOwner(fn (): StaffUser => arqStaff('mover.arq@gms.invalid', ['auditor', 'translator']));
    arqOwner(function () use ($leaver, $mover): void {
        // A whole test is one transaction, so the ended roles end before now().
        DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ? AND role = 'translator'", [$mover->id]);
        DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$leaver->id]);
        DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$leaver->id]);
    });

    $this->actingAs($this->admin);
    $changes = (new JoinersLeaversPage)->changes();
    expect($changes['joiners'])->toHaveCount(1)
        ->and($changes['joiners'][0])->toMatchArray(['name' => 'Synthetic Joining Officer', 'by' => 'Staff second.arq@gms.invalid', 'state' => 'Invitation waiting to be sent'])
        ->and(array_column($changes['roles'], 'name'))->toBe(['Staff mover.arq@gms.invalid'])
        ->and($changes['roles'][0]['change'])->toStartWith('Ended translator · ')
        ->and(array_column($changes['leavers'], 'name'))->toBe(['Staff leaver.arq@gms.invalid']);

    Livewire::test(JoinersLeaversPage::class)
        ->assertSeeInOrder(['Joiners', 'Synthetic Joining Officer', 'Role changes', 'Staff mover.arq@gms.invalid', 'Ended translator', 'Leavers', 'Staff leaver.arq@gms.invalid', 'Roles and sessions ended'])
        ->assertSee('Open Account requests');

    expect(JoinersLeaversPage::invitation('used'))->toBe(['Joined', 'success'])
        ->and(JoinersLeaversPage::invitation('given_up'))->toBe(['Invitation not delivered', 'danger']);

    StaffSession::start(session()->driver());
    $this->get('/admin/joiners-leavers')->assertOk();
});

it('refuses the joiners and leavers over HTTP to the Grievance Office head (issue #1233)', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->head)->get('/admin/joiners-leavers')->assertForbidden();
});
