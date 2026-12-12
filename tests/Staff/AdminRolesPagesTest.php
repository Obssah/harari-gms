<?php

use App\Filament\Admin\Pages\AiSwitchesPage;
use App\Filament\Admin\Pages\AuditIntegrity;
use App\Filament\Admin\Pages\ChannelSettingsPage;
use App\Filament\Admin\Pages\FeatureFlagsPage;
use App\Filament\Admin\Pages\HotlineNumbers;
use App\Filament\Admin\Pages\SystemHealth;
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
| The admin panel for every admin role (issue #412; staff-console-map.md
| §5, §7), with D17 audit integrity and D18 system health. Fixtures by the
| test superuser; the site itself as gms_staff. Synthetic people only.
*/

/** @param  list<string>  $roles */
function arpStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-arp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    foreach ($roles as $role) {
        $locale = in_array($role, ['translator', 'language_reviewer'], true);
        DB::insert(
            'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$user->id, $role, $locale ? 'locale' : 'region', $locale ? 'am' : null, test()->granter, test()->approver],
        );
    }

    return $user->refresh();
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function arpOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/**
 * The titles of every notification sent so far, in order.
 *
 * @return list<string>
 */
function arpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** One synthetic event on the chain, written as the owner. */
function arpEvent(StaffUser $actor): int
{
    return (int) arpOwner(function () use ($actor) {
        DB::select("SELECT audit.append('staff', ?, 'auditor', 'synthetic.arp', NULL, NULL, '{}'::jsonb, NULL)", [$actor->id]);

        return DB::scalar("SELECT max(id) FROM audit.events WHERE action = 'synthetic.arp'");
    });
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Arp');
    $this->approver = $this->staff('Approver Arp');
    $this->admin = arpStaff('admin.arp@gms.invalid', ['administrator']);
    $this->auditor = arpStaff('auditor.arp@gms.invalid', ['auditor']);
    $this->dpo = arpStaff('dpo.arp@gms.invalid', ['dpo']);
    $this->translator = arpStaff('translator.arp@gms.invalid', ['translator']);
    $this->officer = arpStaff('officer.arp@gms.invalid', ['case_officer', 'supervisor']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

it('opens the admin panel to every admin role, and not to case roles', function () {
    $panel = Filament::getPanel('admin');

    expect($this->admin->canAccessPanel($panel))->toBeTrue()
        ->and($this->auditor->canAccessPanel($panel))->toBeTrue()
        ->and($this->dpo->canAccessPanel($panel))->toBeTrue()
        ->and($this->translator->canAccessPanel($panel))->toBeTrue()
        ->and($this->officer->canAccessPanel($panel))->toBeFalse();
});

it('lets each page in only the roles it serves', function () {
    $pages = [HotlineNumbers::class, ChannelSettingsPage::class, FeatureFlagsPage::class, AiSwitchesPage::class, SystemHealth::class, AuditIntegrity::class];
    $who = fn (StaffUser $user): array => (function () use ($user, $pages): array {
        $this->actingAs($user);

        return array_map(fn (string $page): bool => $page::canAccess(), $pages);
    })->call($this);

    expect($who($this->admin))->toBe([true, true, true, true, true, false])
        ->and($who($this->auditor))->toBe([false, false, false, false, false, true])
        ->and($who($this->dpo))->toBe([false, false, false, false, false, true])
        ->and($who($this->translator))->toBe([false, false, false, false, false, false]);
});

it('serves D17 over HTTP to an auditor, and not D18 or the administrator pages', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->auditor)->get('/admin/audit-integrity')->assertOk()->assertSee('The chain has not been checked yet.');
    $this->actingAs($this->auditor)->get('/admin/system-health')->assertForbidden();
    $this->actingAs($this->auditor)->get('/admin/hotlines')->assertForbidden();
});

it('serves D18 over HTTP to an administrator, and not D17', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/system-health')->assertOk()->assertSee('Outbound destinations');
    $this->actingAs($this->admin)->get('/admin/audit-integrity')->assertForbidden();
});

it('shows the chain status to an auditor and checks it now under their name', function () {
    $last = arpEvent($this->auditor);
    $this->actingAs($this->auditor);

    Livewire::test(AuditIntegrity::class)
        ->assertOk()
        ->assertSee('The chain has not been checked yet.')
        ->assertSee('No anchor has been made yet.')
        ->callAction('checkNow');

    $check = arpOwner(fn () => DB::selectOne('SELECT checked_by, sound, up_to_event_id FROM audit.chain_checks ORDER BY id DESC LIMIT 1'));

    expect(arpNotices())->toBe(['The chain is sound'])
        ->and($check->checked_by)->toBe($this->auditor->id)
        ->and($check->sound)->toBeTrue()
        ->and($check->up_to_event_id)->toBeGreaterThanOrEqual($last);

    Livewire::test(AuditIntegrity::class)
        ->assertSee('Sound')
        ->assertSee($this->auditor->id)
        ->assertDontSee('The chain has not been checked yet.');
});

it('says so when the check finds a tampered event', function () {
    $id = arpEvent($this->dpo);
    arpOwner(function () use ($id): void {
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::update("UPDATE audit.events SET data = data || '{\"x\": 1}' WHERE id = ?", [$id]);
        DB::statement('SET LOCAL session_replication_role = origin');
    });
    $this->actingAs($this->dpo);

    Livewire::test(AuditIntegrity::class)->callAction('checkNow');

    expect(arpNotices())->toBe(['The check found a problem']);

    Livewire::test(AuditIntegrity::class)->assertSee('Problem found');
});

it('shows every health check, not run until the scheduler runs them, and the outbound destinations', function () {
    $this->actingAs($this->admin);

    $health = (new SystemHealth)->health();

    expect(array_column($health['checks'], 'status'))->each->toBe('not_run')
        ->and($health['checked_at'])->toBeNull()
        ->and(array_column($health['outbound'], 'purpose'))->toContain('database');

    Livewire::test(SystemHealth::class)
        ->assertOk()
        ->assertSee('No check has run yet.')
        ->assertSee('wal_archiving')
        ->assertSee('private_network');
});
