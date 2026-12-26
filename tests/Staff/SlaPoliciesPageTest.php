<?php

use App\Filament\Admin\Pages\EscalationLaddersPage;
use App\Filament\Admin\Pages\SlaPoliciesPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D05/D06 SLA policies page (issue #418; sla-escalation.md §2, §5;
| Q105, Q107), over SlaPolicies (#285). Fixtures by the test superuser;
| the site itself as gms_staff. Synthetic people and categories only.
*/

const SPP_REASON = 'Synthetic: the region shortened its resolution target.';

/** @param  list<string>  $roles */
function sppStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-spp';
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

function sppCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

function sppWrongCode(StaffUser $user): string
{
    return sppCode($user) === '000000' ? '111111' : '000000';
}

/**
 * The titles of every notification sent so far, in order.
 *
 * @return list<string>
 */
function sppNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function sppOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/**
 * The versions of the policy for $categoryId (null: the region default) and $priority, oldest first.
 *
 * @return list<array<string, mixed>>
 */
function sppVersions(?string $categoryId, string $priority): array
{
    return sppOwner(fn (): array => array_map(fn (object $r): array => (array) $r, DB::select(
        'SELECT v.version, v.created_by, v.reason, v.resolution_days, v.at_risk_pct, v.appeal_days, v.half_time_pct
         FROM sla.sla_policy_versions v JOIN sla.sla_policies p ON p.id = v.policy_id
         WHERE p.category_id IS NOT DISTINCT FROM ?::uuid AND p.priority = ? ORDER BY v.version',
        [$categoryId, $priority],
    )));
}

function sppPolicyId(string $priority): string
{
    return (string) sppOwner(fn () => DB::scalar('SELECT id FROM sla.sla_policies WHERE category_id IS NULL AND priority = ?', [$priority]));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Spp');
    $this->approver = $this->staff('Approver Spp');
    $this->admin = sppStaff('admin.spp@gms.invalid', ['administrator']);
    $this->head = sppStaff('head.spp@gms.invalid', ['grievance_office_head']);
    $this->owner = sppStaff('owner.spp@gms.invalid', ['content_owner']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

it('lets only administrators open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return SlaPoliciesPage::canAccess();
    })->call($this);

    expect([$who($this->admin), $who($this->head), $who($this->owner)])->toBe([true, false, false]);
});

it('serves the page over HTTP to an administrator, with the region defaults', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/sla-policies')->assertOk()
        ->assertSee('Region default')
        ->assertSee('Seeded default');
});

it('refuses the page over HTTP to the Grievance Office head', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->head)->get('/admin/sla-policies')->assertForbidden();
});

it('publishes a new version from the numbers in force, with a reason and a code, and lists every version', function () {
    $before = sppVersions(null, 'standard')[0];
    $id = sppPolicyId('standard');
    $this->actingAs($this->admin);

    $page = Livewire::test(SlaPoliciesPage::class)
        ->mountTableAction('publish', $id)
        ->assertTableActionDataSet(['resolution_days' => $before['resolution_days'], 'at_risk_pct' => $before['at_risk_pct']]);
    $page->setTableActionData(['resolution_days' => $before['resolution_days'] - 5, 'reason' => SPP_REASON, 'step_up_code' => sppCode($this->admin)])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();
    $after = sppVersions(null, 'standard');

    expect(sppNotices())->toBe(['Saved'])
        ->and(count($after))->toBe(2)
        ->and([$after[1]['version'], $after[1]['created_by'], $after[1]['reason'], $after[1]['resolution_days']])
        ->toBe([2, $this->admin->id, SPP_REASON, $before['resolution_days'] - 5])
        ->and([$after[1]['at_risk_pct'], $after[1]['appeal_days'], $after[1]['half_time_pct']])
        ->toBe([$before['at_risk_pct'], $before['appeal_days'], $before['half_time_pct']])
        ->and(count(sppVersions(null, 'urgent')))->toBe(1);
    $versions = '';
    Livewire::test(SlaPoliciesPage::class)
        ->assertSee('Staff admin.spp@gms.invalid')
        ->assertTableActionExists('versions', function (Action $action) use (&$versions): bool {
            $content = $action->getModalContent();
            $versions = $content instanceof View ? $content->render() : '';

            return true;
        }, $id);

    expect($versions)->toContain('Version 2 · Staff admin.spp@gms.invalid')
        ->and($versions)->toContain('Version 1 · Seeded default')
        ->and(strpos($versions, 'Version 2'))->toBeLessThan(strpos($versions, 'Version 1'))
        ->and($versions)->toContain(SPP_REASON)
        ->and($versions)->toContain('L0 reminder at (% of the resolution time)');
});

it('changes nothing on a wrong code', function () {
    $this->actingAs($this->admin);

    Livewire::test(SlaPoliciesPage::class)
        ->callTableAction('publish', sppPolicyId('urgent'), ['resolution_days' => 20, 'reason' => SPP_REASON, 'step_up_code' => sppWrongCode($this->admin)]);

    expect(sppNotices())->toBe(['That code is not right. Try the newest code.'])
        ->and(count(sppVersions(null, 'urgent')))->toBe(1);
});

it('shows the database refusing a number out of its range, and keeps what was typed', function () {
    $this->actingAs($this->admin);

    Livewire::test(SlaPoliciesPage::class)
        ->callTableAction('publish', sppPolicyId('standard'), ['at_risk_pct' => 100, 'reason' => SPP_REASON, 'step_up_code' => sppCode($this->admin)])
        ->assertTableActionDataSet(['at_risk_pct' => 100, 'reason' => SPP_REASON]);

    expect(sppNotices())->toBe(['Not changed'])
        ->and(count(sppVersions(null, 'standard')))->toBe(1);
});

it('checks the form before anything is sent', function () {
    $this->actingAs($this->admin);

    Livewire::test(SlaPoliciesPage::class)
        ->callTableAction('publish', sppPolicyId('standard'), ['resolution_days' => '', 'transfer_cap' => 'two', 'late_days' => 400, 'reason' => 'short', 'step_up_code' => ''])
        ->assertHasTableActionErrors(['resolution_days' => 'required', 'transfer_cap' => 'integer', 'late_days' => 'max', 'reason' => 'min', 'step_up_code' => 'required']);

    expect(sppNotices())->toBe([])
        ->and(count(sppVersions(null, 'standard')))->toBe(1);
});

it('adds a category policy that starts from the numbers that apply to the category now', function () {
    [$category, $closed] = sppOwner(fn (): array => [
        (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('spp_water', 'Water supply') RETURNING id"),
        (string) DB::scalar("INSERT INTO config.categories (key, name, active) VALUES ('spp_closed', 'Closed one', false) RETURNING id"),
    ]);
    $urgent = sppVersions(null, 'urgent')[0];
    $this->actingAs($this->admin);

    Livewire::test(SlaPoliciesPage::class)
        ->callAction('addCategoryPolicy', data: ['category_id' => $closed, 'priority' => 'urgent', 'reason' => SPP_REASON, 'step_up_code' => sppCode($this->admin)])
        ->assertHasActionErrors(['category_id']);
    Livewire::test(SlaPoliciesPage::class)
        ->callAction('addCategoryPolicy', data: ['category_id' => $category, 'priority' => 'urgent', 'reason' => SPP_REASON, 'step_up_code' => sppCode($this->admin)])
        ->assertHasNoActionErrors();
    $added = sppVersions($category, 'urgent');

    expect(sppNotices())->toBe(['Saved'])
        ->and(count($added))->toBe(1)
        ->and([$added[0]['version'], $added[0]['resolution_days'], $added[0]['at_risk_pct'], $added[0]['created_by']])
        ->toBe([1, $urgent['resolution_days'], $urgent['at_risk_pct'], $this->admin->id])
        ->and(sppVersions($closed, 'urgent'))->toBe([]);
    Livewire::test(SlaPoliciesPage::class)->assertSee('spp_water');

    $second = sppOwner(fn (): StaffUser => sppStaff('admin2.spp@gms.invalid', ['administrator']));
    $policy = (string) sppOwner(fn () => DB::scalar("SELECT id FROM sla.sla_policies WHERE category_id = ?::uuid AND priority = 'urgent'", [$category]));
    $this->actingAs($second);
    Livewire::test(SlaPoliciesPage::class)
        ->callTableAction('publish', $policy, ['resolution_days' => 7, 'reason' => SPP_REASON, 'step_up_code' => sppCode($second)])
        ->assertHasNoTableActionErrors();

    expect(array_column(sppVersions($category, 'urgent'), 'resolution_days'))->toBe([$urgent['resolution_days'], 7])
        ->and(count(sppVersions($category, 'standard')))->toBe(0)
        ->and(count(sppVersions(null, 'urgent')))->toBe(1);
});

it('stops an administrator whose role has ended, before the database is asked', function () {
    $this->actingAs($this->admin);
    Livewire::test(SlaPoliciesPage::class)->assertOk();

    sppOwner(fn () => DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '1 day', valid_to = now() - interval '1 minute' WHERE staff_user_id = ?", [$this->admin->id]));

    Livewire::test(SlaPoliciesPage::class)->assertForbidden();
    expect(count(sppVersions(null, 'standard')))->toBe(1);
});

it('shows the region default\'s targets above the table, and what working days are (D05, issue #1229)', function () {
    $this->actingAs($this->admin);
    $default = sppOwner(fn (): array => array_map(fn (object $r): array => (array) $r, DB::select(
        'SELECT p.priority, v.version, v.first_response_working_days, v.resolution_days
         FROM sla.sla_policies p JOIN LATERAL (SELECT * FROM sla.sla_policy_versions WHERE policy_id = p.id ORDER BY version DESC LIMIT 1) v ON true
         WHERE p.category_id IS NULL ORDER BY p.priority',
    )));
    $byPriority = array_column($default, null, 'priority');

    $targets = (new SlaPoliciesPage)->targets();
    expect(array_column($targets, 'priority'))->toBe(['Standard', 'Urgent'])
        ->and($targets[0])->toBe(['priority' => 'Standard', 'first_response' => $byPriority['standard']['first_response_working_days'], 'resolution' => $byPriority['standard']['resolution_days'], 'version' => $byPriority['standard']['version']]);

    Livewire::test(SlaPoliciesPage::class)
        ->assertSeeInOrder([
            'Region default, Standard, version '.$byPriority['standard']['version'],
            'First response in '.$byPriority['standard']['first_response_working_days'].' working days',
            'Resolution in '.$byPriority['standard']['resolution_days'].' days',
            'Region default, Urgent',
        ])
        ->assertSee('Working days are Monday to Friday, without the holidays on the holiday calendar')
        ->assertSee('Holiday calendar')
        ->assertSee('Escalation ladders');
});

it('shows the escalation ladder, read only, with the default\'s numbers and every policy\'s (D06, issue #1229)', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return EscalationLaddersPage::canAccess();
    })->call($this);
    expect([$who($this->admin), $who($this->head), $who($this->owner)])->toBe([true, false, false])
        ->and(EscalationLaddersPage::getNavigationGroup())->toBe('Case configuration')
        ->and(EscalationLaddersPage::getNavigationSort())->toBe(SlaPoliciesPage::getNavigationSort() + 1);

    $numbers = sppOwner(fn (): array => (array) DB::selectOne(
        "SELECT v.version, v.half_time_pct, v.at_risk_pct, v.hold_overdue_working_days, v.no_action_working_days, v.late_days, v.transfer_cap
         FROM sla.sla_policies p JOIN sla.sla_policy_versions v ON v.policy_id = p.id
         WHERE p.category_id IS NULL AND p.priority = 'standard' ORDER BY v.version DESC LIMIT 1",
    ));
    $this->actingAs($this->admin);
    $page = Livewire::test(EscalationLaddersPage::class);
    $ladder = $page->instance()->ladder();

    expect($ladder['version'])->toBe($numbers['version'])
        ->and(array_column($ladder['levels'], 'level'))->toBe(['L0', 'L1', 'L2', 'L3'])
        ->and($ladder['levels'][0]['when'])->toBe([$numbers['half_time_pct'].'% of the resolution time used: a reminder only'])
        ->and($ladder['levels'][1]['when'][0])->toBe($numbers['at_risk_pct'].'% of the resolution time used (at risk)')
        ->and($ladder['levels'][1]['when'][2])->toBe('An on-hold review date passed by '.$numbers['hold_overdue_working_days'].' working days')
        ->and($ladder['levels'][2]['when'][1])->toBe('At L1 for '.$numbers['no_action_working_days'].' working days with no action logged')
        ->and($ladder['levels'][3]['when'][1])->toBe('Missed by more than '.$numbers['late_days'].' days')
        ->and($ladder['levels'][3]['when'][2])->toBe('The transfer cap of '.$numbers['transfer_cap'].' reached');

    $rows = $page->instance()->rows();
    expect(array_slice(array_column($rows, 'covers'), 0, 2))->toBe(['Region default', 'Region default'])
        ->and(array_slice(array_column($rows, 'priority'), 0, 2))->toBe(['Standard', 'Urgent'])
        ->and($rows[0]['numbers']['late_days'])->toBe($numbers['late_days']);

    $page->assertSeeInOrder(['Default ladder', 'L0', 'The assigned officer', 'L1', 'The officer&#039;s supervisor', 'L2', 'L3', 'The Grievance Office head', 'Every policy in force', 'L0 at (%)'], false)
        ->assertSee('Change the numbers on SLA policies')
        ->assertSee('An excluded person is skipped')
        ->assertDontSee('Publish new version');

    StaffSession::start(session()->driver());
    $this->get('/admin/escalation-ladders')->assertOk()->assertSee('Escalation ladders');
});

it('refuses the escalation ladders over HTTP to the Grievance Office head (issue #1229)', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->head)->get('/admin/escalation-ladders')->assertForbidden();
});
