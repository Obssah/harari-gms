<?php

use App\Actions\Access\DisableStaff;
use App\Actions\Access\StaffAccounts;
use App\Actions\Access\UnlockStaffAccount;
use App\Domain\Access\RoleChangeNotFound;
use App\Filament\Admin\Pages\AccountRequestsPage;
use App\Filament\Admin\Pages\RoleRequestsPage;
use App\Filament\Admin\Pages\StaffAccountsPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Auth\StaffSessionRegistry;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Contracts\Session\Session;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D11 part b and D12 staff accounts page (issue #422; Q92, Q109), over
| StaffAccounts, EndRole, DisableStaff, UnlockStaffAccount and
| EndStaffSessions (issue #836). Fixtures by
| the test superuser; the site itself as gms_staff. Synthetic people only.
*/

const SAP_REASON = 'Synthetic: moved to another office last week.';

/** @param  list<string>  $roles */
function sapStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-sap';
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

function sapCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

function sapWrongCode(StaffUser $user): string
{
    return sapCode($user) === '000000' ? '111111' : '000000';
}

/** @return list<string> the titles of every notification sent so far */
function sapNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function sapOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/**
 * "role scope_kind" of $staffId's roles not ended. A role ended in this
 * test's transaction still covers now(), the transaction's start.
 *
 * @return list<string>
 */
function sapRoles(string $staffId): array
{
    return sapOwner(fn (): array => array_map(fn (object $r): string => $r->role.' '.$r->scope_kind, DB::select(
        'SELECT role, scope_kind FROM access.role_assignments WHERE staff_user_id = ? AND valid_to IS NULL ORDER BY role',
        [$staffId],
    )));
}

/** @return object{status: string, locked_at: ?string, failed_sign_ins: int} */
function sapAccount(string $staffId): object
{
    /** @var object{status: string, locked_at: ?string, failed_sign_ins: int} */
    return sapOwner(fn (): object => DB::selectOne('SELECT status, locked_at, failed_sign_ins FROM access.staff_users WHERE id = ?', [$staffId]));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sap');
    $this->approver = $this->staff('Approver Sap');
    $this->admin = sapStaff('admin.sap@gms.invalid', ['administrator']);
    $this->head = sapStaff('head.sap@gms.invalid', ['grievance_office_head']);
    $this->clerk = sapStaff('clerk.sap@gms.invalid', ['auditor']);
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SAP', 'Synthetic office Sap') RETURNING id");
    $this->officeRole = (string) DB::scalar(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?) RETURNING id",
        [$this->clerk->id, $this->office, $this->granter, $this->approver],
    );
    DB::update('UPDATE access.staff_users SET locked_at = now(), failed_sign_ins = 10 WHERE id = ?', [$this->head->id]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets only administrators open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return StaffAccountsPage::canAccess();
    })->call($this);

    expect([$who($this->admin), $who($this->head), $who($this->clerk)])->toBe([true, false, false]);
});

it('serves every account with its roles in force and their scopes, and no secret', function () {
    StaffSession::start(session()->driver());
    sapOwner(function (): void {
        $unit = (string) DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'UNIT-SAP', 'Synthetic unit Sap') RETURNING id", [$this->office]);
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'supervisor', 'unit', ?, ?, ?)",
            [$this->head->id, $unit, $this->granter, $this->approver],
        );
    });

    $this->actingAs($this->admin)->get('/admin/staff-accounts')->assertOk()
        ->assertSee('clerk.sap@gms.invalid')
        ->assertSee('case_officer · OFF-SAP')
        ->assertSee('auditor · Region')
        ->assertSee('supervisor · OFF-SAP / UNIT-SAP')
        ->assertSee('Locked')
        ->assertDontSee('synthetic-password-sap')
        ->assertDontSee((string) $this->clerk->getAppAuthenticationSecret());
});

it('refuses the page over HTTP to the Grievance Office head', function () {
    StaffSession::start(session()->driver());
    sapOwner(fn () => DB::update('UPDATE access.staff_users SET locked_at = NULL WHERE id = ?', [$this->head->id]));

    $this->actingAs($this->head)->get('/admin/staff-accounts')->assertForbidden();
});

it('ends one role with a reason and a code, and keeps the others', function () {
    $this->actingAs($this->admin);

    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('endRole', $this->clerk->id, ['assignment_id' => $this->officeRole, 'reason' => SAP_REASON, 'step_up_code' => sapCode($this->admin)])
        ->assertHasNoTableActionErrors();
    $ended = sapOwner(fn () => DB::selectOne('SELECT ended_by, reason FROM access.role_ends WHERE assignment_id = ?', [$this->officeRole]));

    expect(sapNotices())->toBe(['Saved'])
        ->and(sapRoles($this->clerk->id))->toBe(['auditor region'])
        ->and([$ended->ended_by, $ended->reason])->toBe([$this->admin->id, SAP_REASON]);
});

it('changes nothing on a wrong code or a form that is not complete', function () {
    $this->actingAs($this->admin);

    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('endRole', $this->clerk->id, ['assignment_id' => $this->officeRole, 'reason' => SAP_REASON, 'step_up_code' => sapWrongCode($this->admin)]);
    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('endRole', $this->clerk->id, ['assignment_id' => null, 'reason' => 'short', 'step_up_code' => ''])
        ->assertHasTableActionErrors(['assignment_id' => 'required', 'reason' => 'min', 'step_up_code' => 'required']);
    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('endRole', $this->clerk->id, ['assignment_id' => sapOwner(fn () => (string) DB::scalar('SELECT id FROM access.role_assignments WHERE staff_user_id = ?', [$this->admin->id])), 'reason' => SAP_REASON, 'step_up_code' => sapCode($this->admin)])
        ->assertHasTableActionErrors(['assignment_id' => 'in']);

    expect(sapNotices())->toBe(['That code is not right. Try the newest code.'])
        ->and(sapRoles($this->clerk->id))->toBe(['auditor region', 'case_officer office'])
        ->and(sapRoles($this->admin->id))->toBe(['administrator region']);
});

it('offers no change on one\'s own account, Disable only on active ones and Unlock only on locked ones', function () {
    $this->actingAs($this->admin);
    sapOwner(fn () => DB::update('UPDATE access.staff_users SET locked_at = now() WHERE id = ?', [$this->admin->id]));

    Livewire::test(StaffAccountsPage::class)
        ->assertTableActionHidden('endRole', $this->admin->id)
        ->assertTableActionHidden('disable', $this->admin->id)
        ->assertTableActionHidden('unlock', $this->admin->id)
        ->assertTableActionVisible('endRole', $this->clerk->id)
        ->assertTableActionVisible('disable', $this->clerk->id)
        ->assertTableActionHidden('unlock', $this->clerk->id)
        ->assertTableActionVisible('unlock', $this->head->id)
        ->assertTableActionHidden('endRole', $this->granter);

    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('disable', $this->clerk->id, ['reason' => SAP_REASON, 'step_up_code' => sapCode($this->admin)])
        ->assertHasNoTableActionErrors();
    Livewire::test(StaffAccountsPage::class)
        ->assertTableActionHidden('disable', $this->clerk->id)
        ->assertTableActionHidden('endRole', $this->clerk->id)
        ->assertSee('Disabled');

    expect(sapNotices())->toBe(['Saved'])
        ->and(sapAccount($this->clerk->id)->status)->toBe('disabled')
        ->and(sapRoles($this->clerk->id))->toBe([]);
});

it('says how many open cases a leaver leaves without an officer', function () {
    $this->actingAs($this->admin);
    app()->bind(DisableStaff::class, fn () => new class
    {
        public function handle(StaffUser $administrator, string $staffId, string $reason, ?string $sourceIp = null): int
        {
            return $staffId === test()->clerk->id && $reason === SAP_REASON ? 2 : 0;
        }
    });

    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('disable', $this->clerk->id, ['reason' => SAP_REASON, 'step_up_code' => sapCode($this->admin)]);

    expect(sapNotices())->toBe(['Saved', '2 open cases now have no officer who can act on them.']);
});

it('signs another active person out everywhere with a code, and changes nothing on a wrong code', function () {
    $this->actingAs($this->admin);
    $theirs = new Store('sap', session()->driver()->getHandler());
    $theirs->start();
    StaffSession::start($theirs);
    $theirs->save();
    app(StaffSessionRegistry::class)->add($this->clerk->id, $theirs->getId());
    StaffSession::start(session()->driver());
    $ended = fn (StaffUser $user, Session $session): ?string => StaffSession::endReason($session, sapOwner(fn (): StaffUser => StaffUser::query()->findOrFail($user->id)));
    sapOwner(fn () => DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->granter]));

    Livewire::test(StaffAccountsPage::class)
        ->assertTableActionHidden('endSessions', $this->admin->id)
        ->assertTableActionHidden('endSessions', $this->granter)
        ->assertTableActionVisible('endSessions', $this->clerk->id)
        ->callTableAction('endSessions', $this->clerk->id, ['step_up_code' => sapWrongCode($this->admin)]);
    $before = $ended($this->clerk, $theirs);
    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('endSessions', $this->clerk->id, ['step_up_code' => ''])
        ->assertHasTableActionErrors(['step_up_code' => 'required']);
    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('endSessions', $this->clerk->id, ['step_up_code' => sapCode($this->admin)])
        ->assertHasNoTableActionErrors();

    expect(sapNotices())->toBe(['That code is not right. Try the newest code.', 'Saved'])
        ->and($before)->toBeNull()
        ->and($ended($this->clerk, $theirs))->toBe('revoked')
        ->and($ended($this->admin, session()->driver()))->toBeNull()
        ->and(session()->driver()->getHandler()->read($theirs->getId()))->toBe('')
        ->and(app(StaffSessionRegistry::class)->list($this->clerk->id, '', session()->driver()->getHandler()))->toBe([])
        ->and(sapOwner(fn () => DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'auth.session_ended' AND actor_ref = ? AND data->>'reason' = 'ended_by_administrator'", [$this->clerk->id])))->toBe(1)
        ->and(sapAccount($this->clerk->id)->status)->toBe('active')
        ->and(sapRoles($this->clerk->id))->toBe(['auditor region', 'case_officer office'])
        ->and(sapOwner(fn () => DB::scalar("SELECT actor_ref FROM audit.events WHERE action = 'access.staff_sessions_ended' AND subject = ?", ['access.staff_users:'.$this->clerk->id])))->toBe($this->admin->id);
});

it('unlocks a locked account, and shows a refusal', function () {
    $this->actingAs($this->admin);

    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('unlock', $this->head->id);

    expect(sapNotices())->toBe(['Saved'])
        ->and([sapAccount($this->head->id)->locked_at, sapAccount($this->head->id)->failed_sign_ins])->toBe([null, 0]);
    Livewire::test(StaffAccountsPage::class)->assertTableActionHidden('unlock', $this->head->id);

    sapOwner(fn () => DB::update('UPDATE access.staff_users SET locked_at = now() WHERE id = ?', [$this->clerk->id]));
    app()->bind(UnlockStaffAccount::class, fn () => throw new RoleChangeNotFound('That account is not locked.'));
    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('unlock', $this->clerk->id);

    expect(sapNotices())->toBe(['Not changed'])
        ->and(sapAccount($this->clerk->id)->locked_at)->not->toBeNull();
});

/**
 * Officials for the D01 part c tests (issue #432): Free and Taken on an
 * active position, Gone not active, and Taken linked to the head; Idle,
 * Shut and Far active, in a position, unit or office that is not.
 *
 * @return array<string, string>
 */
function sapOfficials(): array
{
    return sapOwner(function (): array {
        $unit = (string) DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'UNIT-SAP', 'Synthetic unit Sap') RETURNING id", [test()->office]);
        $position = (string) DB::scalar("INSERT INTO directory.positions (unit_id, code, title, rank) VALUES (?, 'POS-SAP', 'Synthetic head Sap', 2) RETURNING id", [$unit]);
        $official = fn (string $name, bool $active): string => (string) DB::scalar(
            'INSERT INTO directory.officials (position_id, display_name, active) VALUES (?, ?, ?) RETURNING id',
            [$position, $name, $active],
        );
        $ids = ['free' => $official('Free Sap', true), 'taken' => $official('Taken Sap', true), 'gone' => $official('Gone Sap', false)];
        $closedOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-SAP-X', 'Closed office Sap', false) RETURNING id");
        $closedUnit = (string) DB::scalar("INSERT INTO directory.units (office_id, code, name, active) VALUES (?, 'UNIT-SAP-X', 'Closed unit Sap', false) RETURNING id", [test()->office]);
        $openUnit = (string) DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'UNIT-SAP-Y', 'Open unit Sap') RETURNING id", [$closedOffice]);
        foreach (['idle' => [$unit, false], 'shut' => [$closedUnit, true], 'far' => [$openUnit, true]] as $key => [$in, $active]) {
            $at = (string) DB::scalar("INSERT INTO directory.positions (unit_id, code, title, rank, active) VALUES (?, ?, 'Synthetic post Sap', 3, ?) RETURNING id", [$in, 'POS-SAP-'.strtoupper($key), $active]);
            $ids[$key] = (string) DB::scalar('INSERT INTO directory.officials (position_id, display_name) VALUES (?, ?) RETURNING id', [$at, ucfirst($key).' Sap']);
        }
        DB::update('UPDATE directory.officials SET staff_user_id = ? WHERE id = ?', [test()->head->id, $ids['taken']]);

        return $ids;
    });
}

/** The id of the official linked to $staffId, or null. */
function sapLinked(string $staffId): ?string
{
    return sapOwner(fn (): ?string => DB::scalar('SELECT id FROM directory.officials WHERE staff_user_id = ?', [$staffId]));
}

it('shows the official each account is linked to', function () {
    StaffSession::start(session()->driver());
    sapOfficials();

    $this->actingAs($this->admin)->get('/admin/staff-accounts')->assertOk()
        ->assertSee('Taken Sap · OFF-SAP / UNIT-SAP / POS-SAP');
});

it('links an active account to an official no one is linked to, and unlinks it', function () {
    $ids = sapOfficials();
    $this->actingAs($this->admin);

    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('linkOfficial', $this->clerk->id, ['official_id' => $ids['free']])
        ->assertHasNoTableActionErrors()
        ->assertSee('Free Sap · OFF-SAP / UNIT-SAP / POS-SAP');
    $linked = sapLinked($this->clerk->id);
    Livewire::test(StaffAccountsPage::class)
        ->assertTableColumnStateSet('official', 'Free Sap · OFF-SAP / UNIT-SAP / POS-SAP', $this->clerk->id)
        ->assertTableActionHidden('linkOfficial', $this->clerk->id)
        ->callTableAction('unlinkOfficial', $this->clerk->id)
        ->assertDontSee('Free Sap · OFF-SAP / UNIT-SAP / POS-SAP');
    $audited = sapOwner(fn (): string => (string) DB::scalar(
        "SELECT string_agg(actor_role, ',' ORDER BY id) FROM audit.events WHERE action = 'directory.official_linked' AND actor_ref = ?",
        [$this->admin->id],
    ));

    expect(sapNotices())->toBe(['Saved', 'Saved'])
        ->and($linked)->toBe($ids['free'])
        ->and(sapLinked($this->clerk->id))->toBeNull()
        ->and($audited)->toBe('administrator,administrator');
});

it('offers only active officials no one is linked to', function () {
    $ids = sapOfficials();
    $this->actingAs($this->admin);

    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('linkOfficial', $this->clerk->id, ['official_id' => $ids['taken']])
        ->assertHasTableActionErrors(['official_id' => 'in']);
    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('linkOfficial', $this->clerk->id, ['official_id' => $ids['gone']])
        ->assertHasTableActionErrors(['official_id' => 'in']);
    foreach (['idle', 'shut', 'far'] as $key) {
        Livewire::test(StaffAccountsPage::class)
            ->callTableAction('linkOfficial', $this->clerk->id, ['official_id' => $ids[$key]])
            ->assertHasTableActionErrors(['official_id' => 'in']);
    }
    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('linkOfficial', $this->clerk->id, ['official_id' => null])
        ->assertHasTableActionErrors(['official_id' => 'required']);

    expect(sapNotices())->toBe([])
        ->and(sapLinked($this->clerk->id))->toBeNull()
        ->and(sapLinked($this->head->id))->toBe($ids['taken']);
});

it('offers no link on one\'s own account or a disabled one, and Unlink only on a linked one', function () {
    $ids = sapOfficials();
    sapOwner(fn () => DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->granter]));
    $this->actingAs($this->admin);

    Livewire::test(StaffAccountsPage::class)
        ->assertTableActionHidden('linkOfficial', $this->admin->id)
        ->assertTableActionHidden('unlinkOfficial', $this->admin->id)
        ->assertTableActionHidden('linkOfficial', $this->granter)
        ->assertTableActionVisible('linkOfficial', $this->clerk->id)
        ->assertTableActionHidden('unlinkOfficial', $this->clerk->id)
        ->assertTableActionHidden('linkOfficial', $this->head->id)
        ->assertTableActionVisible('unlinkOfficial', $this->head->id);

    sapOwner(fn () => DB::update('UPDATE directory.officials SET staff_user_id = ? WHERE id = ?', [$this->admin->id, $ids['free']]));
    Livewire::test(StaffAccountsPage::class)->assertTableActionHidden('unlinkOfficial', $this->admin->id);
});

it('shows the database refusing a link or an unlink', function () {
    $ids = sapOfficials();
    sapOwner(function (): void {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION public.sap_refuse_link() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              RAISE EXCEPTION 'synthetic refusal' USING ERRCODE = '42501';
            END
            $$;
            CREATE TRIGGER sap_refuse_link BEFORE UPDATE OF staff_user_id ON directory.officials
              FOR EACH ROW EXECUTE FUNCTION public.sap_refuse_link();
            SQL);
    });
    $this->actingAs($this->admin);

    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('linkOfficial', $this->clerk->id, ['official_id' => $ids['free']]);
    Livewire::test(StaffAccountsPage::class)
        ->callTableAction('unlinkOfficial', $this->head->id);

    expect(sapNotices())->toBe(['Not changed', 'Not changed'])
        ->and(sapLinked($this->clerk->id))->toBeNull()
        ->and(sapLinked($this->head->id))->toBe($ids['taken']);
});

it('shows when each account last signed in, in Addis Ababa time, from the audit log', function () {
    StaffSession::start(session()->driver());
    $at = sapOwner(function (): string {
        DB::select("SELECT audit.append('staff', ?::uuid, NULL, 'auth.signed_in', NULL, NULL, '{}'::jsonb, NULL)", [$this->clerk->id]);

        return (string) DB::scalar("SELECT to_char(now() AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI')");
    });

    $this->actingAs($this->admin);

    expect(array_keys(app(StaffAccounts::class)->lastSignIns($this->admin)))->toBe([$this->clerk->id]);
    Livewire::test(StaffAccountsPage::class)
        ->assertTableColumnFormattedStateSet('last_sign_in', $at, $this->clerk->id)
        ->assertTableColumnStateNotSet('last_sign_in', $at, $this->head->id);
    $this->get('/admin/staff-accounts')->assertOk()
        ->assertSee('Last sign-in')
        ->assertSee($at)
        ->assertSee('Never');
});

it('opens Account requests and Role requests from two buttons, and badges the demo accounts (D11, issue #1233)', function () {
    // Only the owner marks a demo account (ADR-0048).
    sapOwner(function (): void {
        DB::statement('SET ROLE gms_owner');
        DB::update("UPDATE access.staff_users SET demo_key = 'synthetic-demo-sap' WHERE id = ?", [$this->clerk->id]);
    });
    $this->actingAs($this->admin);

    $page = Livewire::test(StaffAccountsPage::class)
        ->assertActionVisible('askForAccount')
        ->assertActionHasUrl('askForAccount', AccountRequestsPage::getUrl())
        ->assertActionVisible('requestRole')
        ->assertActionHasUrl('requestRole', RoleRequestsPage::getUrl())
        ->assertSee('Ask for an account')
        ->assertSee('Request a role');
    $rows = $page->instance()->rows();

    expect($rows[$this->clerk->id]['demo'])->toBe('DEMO')
        ->and($rows[$this->admin->id]['demo'])->toBeNull();
    $page->assertTableColumnStateSet('demo', 'DEMO', $this->clerk->id)->assertSee('DEMO');
});

it('shows the scopes of the roles in force and the rule on linked officials (D11, issue #1233)', function () {
    $this->actingAs($this->admin);

    $summary = (new StaffAccountsPage)->summary();
    $count = fn (string $kind): int => (int) sapOwner(fn () => DB::scalar(
        "SELECT count(*) FROM access.role_assignments r JOIN access.staff_users s ON s.id = r.staff_user_id
         WHERE s.status = 'active' AND now() <@ tstzrange(r.valid_from, r.valid_to) AND r.scope_kind = ?",
        [$kind],
    ));
    expect($summary['scopes'])->toBe(['region' => $count('region'), 'office' => $count('office'), 'unit' => $count('unit'), 'independent_queue' => $count('independent_queue'), 'locale' => $count('locale')])
        ->and($summary['scopes']['office'])->toBeGreaterThanOrEqual(1);

    Livewire::test(StaffAccountsPage::class)
        ->assertSeeInOrder(['Scopes', 'The whole region', (string) $summary['scopes']['region'], 'One office', (string) $summary['scopes']['office']])
        ->assertSee('An account linked to an official is kept from the open cases that name that official');
});
