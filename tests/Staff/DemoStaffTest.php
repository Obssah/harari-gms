<?php

use App\Actions\Access\CreateDemoStaff;
use App\Actions\Access\CreateFirstAdmin;
use App\Actions\Access\DemoSignIn;
use App\Actions\Messaging\SetStaffAlerts;
use App\Domain\Access\DemoStaffRefused;
use App\Filament\Admin\Pages\AuditLogPage;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\Pages\MySessions;
use App\Filament\Pages\NotificationsPage;
use App\Filament\Support\DemoLogin;
use App\Filament\Support\StaffAddress;
use App\Models\StaffUser;
use App\Support\Auth\DemoMode;
use App\Support\Auth\StaffSession;
use App\Support\Health\Checks\DemoStaffCheck;
use Database\Seeders\DirectorySeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

/*
| Demo staff on a staging installation (ADR-0048): `gms:demo-staff` makes
| one synthetic account per staff role, never an administrator, and the
| staff sign-in page offers a button per account that signs in without a
| password or a code. Off on production and unless switched on; a demo
| session keeps no address and cannot change the shared account.
| Fixtures by the test superuser; the site itself as gms_staff. Synthetic
| people only.
*/

beforeEach(function (): void {
    $this->seed(DirectorySeeder::class);
    app(CreateFirstAdmin::class)->handle('Synthetic Sole Admin Dst', 'sole.admin.dst@synthetic.gms.test', Hash::make('blue kettle over nine bridges'));
    $this->installer = (string) DB::scalar("SELECT id FROM access.staff_users WHERE email = 'installation@gms.invalid'");
    config(['gms.demo_sign_in' => true]);
    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function (): void {
    DB::statement('RESET ROLE');
});

/** Makes the demo staff with the command, as the test superuser stands in for the migrator. */
function dstMake(): void
{
    test()->artisan('gms:demo-staff', ['--yes' => true])->assertExitCode(0);
}

/** The demo account $key. */
function dstAccount(string $key): StaffUser
{
    return StaffUser::query()->where('demo_key', $key)->firstOrFail();
}

/** The roles in force of $staffId, as "role scope_kind office-code locale" lines, sorted. */
function dstRoles(string $staffId): array
{
    $rows = DB::select(<<<'SQL'
        SELECT a.role, a.scope_kind, o.code, a.scope_locale FROM access.role_assignments a
        LEFT JOIN directory.offices o ON o.id = a.scope_id
        WHERE a.staff_user_id = ? AND a.valid_to IS NULL ORDER BY a.role
    SQL, [$staffId]);

    return array_map(fn (object $r): string => trim("{$r->role} {$r->scope_kind} {$r->code} {$r->scope_locale}"), $rows);
}

/** The SQLSTATE that $call fails with, inside a transaction that is rolled back, as the login role $role. */
function dstStateAs(string $role, Closure $call): ?string
{
    DB::beginTransaction();

    try {
        DB::statement('SET LOCAL SESSION AUTHORIZATION '.$role);
        $call();

        return null;
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } finally {
        DB::rollBack();
    }
}

it('makes one demo account per staff role, never an administrator, with roles no real person granted', function (): void {
    $this->artisan('gms:demo-staff', ['--yes' => true])
        ->expectsOutputToContain('triage-officer')
        ->expectsOutputToContain('Demo sign-in is on for this process')
        ->assertExitCode(0);

    $roster = DemoMode::roster();
    $setup = DB::selectOne("SELECT id, status, password_hash FROM access.staff_users WHERE email = 'demo-setup@gms.invalid'");
    $grants = DB::select('SELECT DISTINCT granted_by, approved_by FROM access.role_assignments a JOIN access.staff_users s ON s.id = a.staff_user_id WHERE s.demo_key IS NOT NULL');
    $events = DB::select("SELECT actor_kind, data FROM audit.events WHERE action = 'access.demo_staff_created'");

    expect(StaffUser::query()->whereNotNull('demo_key')->count())->toBe(count($roster))
        ->and($setup->status)->toBe('disabled')
        ->and($setup->password_hash)->toBeNull()
        ->and($grants)->toHaveCount(1)
        ->and($grants[0]->granted_by)->toBe($setup->id)
        ->and($grants[0]->approved_by)->toBe($this->installer)
        ->and((int) DB::scalar("SELECT count(*) FROM access.role_assignments a JOIN access.staff_users s ON s.id = a.staff_user_id WHERE s.demo_key IS NOT NULL AND a.role = 'administrator'"))->toBe(0)
        ->and($events)->toHaveCount(count($roster))
        ->and(array_unique(array_column($events, 'actor_kind')))->toBe(['system'])
        ->and(implode(' ', array_column($events, 'data')))->not->toContain('@');

    foreach ($roster as $key => $entry) {
        $account = dstAccount($key);
        $wanted = array_map(fn (array $r): string => trim($r['role'].' '.$r['scope_kind'].' '.($r['office'] ?? '').' '.($r['locale'] ?? '')), $entry['roles']);
        sort($wanted);

        expect($account->name)->toBe($entry['name'])
            ->and($account->email)->toBe($key.'@demo.gms.invalid')
            ->and($account->status)->toBe('active')
            ->and($account->password_hash)->toBeNull()
            ->and($account->mfa_confirmed_at)->not->toBeNull()
            ->and($account->getAppAuthenticationSecret())->toMatch('/^[A-Z2-7]{16,}$/')
            ->and(dstRoles($account->id))->toBe($wanted);
    }

    $water = (string) DB::scalar("SELECT id FROM directory.offices WHERE code = 'O-WATER'");
    expect(DB::scalar('SELECT office_id FROM access.staff_scopes WHERE staff_user_id = ?', [dstAccount('case-officer-water')->id]))->toBe($water);
});

it('leaves the accounts alone when run again, disables them with --remove and brings them back', function (): void {
    dstMake();
    $before = dstAccount('triage-officer');

    $this->artisan('gms:demo-staff', ['--yes' => true])->expectsOutputToContain('kept')->assertExitCode(0);
    expect(dstAccount('triage-officer')->getAppAuthenticationSecret())->toBe($before->getAppAuthenticationSecret());

    $this->artisan('gms:demo-staff', ['--remove' => true, '--yes' => true])
        ->expectsOutputToContain('Disabled '.count(DemoMode::roster()).' demo staff account(s)')
        ->assertExitCode(0);

    expect(StaffUser::query()->whereNotNull('demo_key')->where('status', 'active')->count())->toBe(0)
        ->and((int) DB::scalar('SELECT count(*) FROM access.role_assignments a JOIN access.staff_users s ON s.id = a.staff_user_id WHERE s.demo_key IS NOT NULL AND a.valid_to IS NULL'))->toBe(0)
        ->and((int) DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'access.demo_staff_removed'"))->toBe(1);

    $this->artisan('gms:demo-staff', ['--yes' => true])->expectsOutputToContain('restored')->assertExitCode(0);

    expect(dstAccount('triage-officer')->status)->toBe('active')
        ->and(dstAccount('triage-officer')->id)->toBe($before->id)
        ->and(dstRoles($before->id))->toBe(['triage_officer region']);
});

it('refuses on a production installation, where removing still works', function (): void {
    dstMake();
    $this->app['env'] = 'production';

    $this->artisan('gms:demo-staff', ['--yes' => true])
        ->expectsOutputToContain('staging installation only')
        ->assertExitCode(1);

    expect(fn () => app(CreateDemoStaff::class)->handle())->toThrow(DemoStaffRefused::class, 'staging installation only')
        ->and(DemoMode::enabled())->toBeFalse()
        ->and(app(DemoSignIn::class)->available())->toBe([])
        ->and(DemoLogin::signIn('triage-officer'))->toBeNull();

    $this->artisan('gms:demo-staff', ['--remove' => true, '--yes' => true])->assertExitCode(0);
    expect(StaffUser::query()->whereNotNull('demo_key')->where('status', 'active')->count())->toBe(0);
});

it('never lets a demo account be an administrator, however it is asked for', function (): void {
    dstMake();
    $demo = dstAccount('auditor');
    $admin = (string) DB::scalar("SELECT staff_user_id FROM access.role_assignments WHERE role = 'administrator'");

    // In its own savepoint, so the refusal leaves the test's transaction usable.
    expect(fn () => DB::transaction(fn () => DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'administrator', 'region', ?, ?)",
        [$demo->id, $admin, $this->installer],
    )))->toThrow(QueryException::class, 'never an administrator');

    expect(fn () => DB::transaction(function (): void {
        DB::statement('SET LOCAL ROLE gms_owner');
        // A stored secret has the P2 form (staff_users_mfa_secret_p2); this one is never read.
        DB::select("SELECT * FROM access.create_demo_staff('demo-admin', 'Demo Admin', '[{\"role\": \"administrator\", \"scope_kind\": \"region\"}]'::jsonb, 'p2v1.synthetic')");
    }))->toThrow(QueryException::class, 'never an administrator');
});

it('lets nobody but the owner change a demo account\'s key, password or authenticator, and never locks it', function (): void {
    dstMake();
    $demo = dstAccount('triage-officer');
    $real = (string) DB::scalar("SELECT staff_user_id FROM access.role_assignments WHERE role = 'administrator'");

    expect($this->isDenied(fn () => $this->asRole('gms_staff', $demo->id, fn () => DB::update("UPDATE access.staff_users SET password_hash = 'x' WHERE id = ?", [$demo->id]))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $demo->id, fn () => DB::update('UPDATE access.staff_users SET app_authentication_secret_enc = NULL, mfa_confirmed_at = NULL WHERE id = ?', [$demo->id]))))->toBeTrue()
        ->and($this->isDenied(fn () => DB::update("UPDATE access.staff_users SET demo_key = 'not-demo' WHERE id = ?", [$real])))->toBeTrue();

    for ($i = 0; $i < 12; $i++) {
        DB::select('SELECT access.sign_in_failed(?)', [$demo->id]);
    }

    $after = DB::selectOne('SELECT failed_sign_ins, locked_at FROM access.staff_users WHERE id = ?', [$demo->id]);
    expect((int) $after->failed_sign_ins)->toBe(12)
        ->and($after->locked_at)->toBeNull();
});

it('is the owner\'s alone: no runtime role may make or remove demo staff', function (string $role): void {
    expect(dstStateAs($role, fn () => DB::select("SELECT * FROM access.create_demo_staff('demo-x', 'Demo X', '[{\"role\": \"auditor\", \"scope_kind\": \"region\"}]'::jsonb, 'x')")))->toBe('42501')
        ->and(dstStateAs($role, fn () => DB::select('SELECT access.remove_demo_staff()')))->toBe('42501');
})->with(['gms_citizen', 'gms_staff', 'gms_worker', 'gms_report', 'gms_audit', 'gms_migrator']);

it('fails the health check only for demo staff on a production installation', function (): void {
    expect(DemoStaffCheck::evaluate(true, true)->status->value)->toBe('failed')
        ->and(DemoStaffCheck::evaluate(false, true)->status->value)->toBe('ok')
        ->and(DemoStaffCheck::evaluate(true, false)->status->value)->toBe('ok');

    dstMake();
    expect((bool) dstStateAs('gms_worker', fn () => DB::select('SELECT access.demo_staff_present()')))->toBeFalse();
});

it('shows no demo sign-in and signs in nobody while it is switched off', function (): void {
    dstMake();
    config(['gms.demo_sign_in' => false]);
    DB::statement('SET ROLE gms_staff');

    Livewire::test(Login::class)->assertDontSee('Demo sign-in');

    expect(DemoLogin::signIn('triage-officer'))->toBeNull();
    $this->assertGuest();
});

it('offers a button per demo account and signs in as one, with no address on the audit chain', function (): void {
    dstMake();
    DB::statement('SET ROLE gms_staff');
    Cache::flush();

    Livewire::test(Login::class)
        ->assertSee('Demo sign-in')
        ->assertSee('Triage officer')
        ->assertSee('Case officer (Water)')
        ->assertSee('Data protection officer')
        ->assertDontSee('Administrator')
        // Folded until its heading is pressed, on every visit (issue #1252).
        ->assertSeeHtml('isCollapsed: true')
        ->assertSeeHtml('aria-expanded="false"')
        ->assertDontSeeHtml('$persist(');

    $user = DemoLogin::signIn('triage-officer');
    $this->assertAuthenticatedAs(dstAccount('triage-officer'));
    expect(session()->get('staff_session.started_at'))->toBeInt();

    DB::statement('RESET ROLE');
    $event = DB::selectOne("SELECT data, source_ip FROM audit.events WHERE action = 'auth.signed_in' AND actor_ref = ?", [$user?->id]);

    expect(json_decode($event->data, true, 512, JSON_THROW_ON_ERROR))->toBe(['factor' => 'demo'])
        ->and($event->source_ip)->toBeNull()
        ->and(DemoLogin::signIn('no-such-role'))->toBeNull();
});

it('signs in no real account through the demo path', function (): void {
    DB::statement('SET ROLE gms_staff');

    expect(app(DemoSignIn::class)->available())->toBe([])
        ->and(DemoLogin::signIn('triage-officer'))->toBeNull();
    $this->assertGuest();
});

it('ends a demo session once demo sign-in is switched off', function (): void {
    dstMake();
    $demo = dstAccount('triage-officer');
    DB::statement('SET ROLE gms_staff');
    StaffSession::start(session()->driver());

    $this->actingAs($demo)->get('/')->assertOk()->assertSee('Demo sign-in as Demo Triage Officer');

    config(['gms.demo_sign_in' => false]);
    $this->get('/')->assertRedirectContains('login');

    DB::statement('RESET ROLE');
    expect(DB::scalar("SELECT data->>'reason' FROM audit.events WHERE action = 'auth.session_ended' AND actor_ref = ?", [$demo->id]))->toBe('demo_off');
});

it('keeps a demo account away from its profile, sessions and alerts, and keeps no address', function (): void {
    dstMake();
    $demo = dstAccount('case-officer-water');
    DB::statement('SET ROLE gms_staff');
    StaffSession::start(session()->driver());
    $this->actingAs($demo);

    expect(EditProfile::canAccess())->toBeFalse()
        ->and(StaffAddress::current())->toBeNull()
        ->and(fn () => app(SetStaffAlerts::class)->handle($demo, 'email', 'daily', 'en'))->toThrow(InvalidArgumentException::class, 'demo account');

    $this->get('/profile')->assertForbidden();
    Livewire::test(MySessions::class)
        ->assertSee('This is a demo account')
        ->call('endOtherSessions')
        ->assertNotified('Demo sign-ins share one account: its sessions cannot be ended here.');
    Livewire::test(NotificationsPage::class)->assertActionHidden('alerts');
});

it('shows a demo auditor no address and no real staff name, and no export', function (): void {
    dstMake();
    $real = StaffUser::query()->where('email', 'sole.admin.dst@synthetic.gms.test')->firstOrFail();
    DB::select("SELECT audit.append('staff', ?::uuid, 'administrator', 'synthetic.dst.changed', NULL, NULL, '{}'::jsonb, '203.0.113.9'::inet)", [$real->id]);
    DB::statement('SET ROLE gms_staff');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(dstAccount('auditor'));

    Livewire::test(AuditLogPage::class)
        ->filterTable('find', ['actor' => null, 'reference' => null, 'action' => 'synthetic.dst', 'from' => null, 'to' => null])
        ->assertSee('synthetic.dst.changed')
        ->assertSee('A staff account')
        ->assertDontSee('203.0.113.9')
        ->assertDontSee('Synthetic Sole Admin Dst')
        ->assertActionHidden('export');
});
