<?php

use App\Actions\Sla\SlaPolicies;
use App\Domain\Sla\SlaPolicyRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/*
| Listing and publishing SLA policy versions (D05, D06; issue #285;
| sla-escalation.md §2, §5; Q105, Q107). Synthetic staff, categories and
| reasons only.
*/

const SLP_REASON = 'Synthetic: water cases need a shorter first response.';

function slpStaff(string $name, ?string $role): StaffUser
{
    $id = test()->staff($name);
    if ($role !== null) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$id, $role, test()->granter, test()->approver],
        );
    }

    return StaffUser::query()->findOrFail($id);
}

function slpStepUp(StaffUser $user): void
{
    StaffContext::run($user->id, fn () => DB::select("SELECT access.record_step_up('sla.policy_publish', NULL)"));
}

/** What $callback throws, or null. */
function slpThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

function slpVersions(): int
{
    return (int) DB::scalar('SELECT count(*) FROM sla.sla_policy_versions');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Slp');
    $this->approver = $this->staff('Approver Slp');
    $this->admin = slpStaff('Admin Slp', 'administrator');
    $this->officer = slpStaff('Officer Slp', 'case_officer');
    $this->policies = new SlaPolicies;
});

it('lists the region default policies to any staff member, with every number of the version in force', function () {
    $list = $this->policies->list($this->officer);

    expect(array_map(fn (array $p): array => [$p['category_key'], $p['priority'], $p['version'], $p['reason'], $p['published_by_name']], $list))
        ->toBe([[null, 'standard', 1, null, null], [null, 'urgent', 1, null, null]])
        ->and(array_keys($list[0]['numbers']))->toBe(SlaPolicies::NUMBERS)
        ->and($list[0]['numbers'])->toMatchArray(['resolution_days' => 21, 'at_risk_pct' => 75, 'half_time_pct' => 50, 'late_days' => 7, 'hold_overdue_working_days' => 3, 'no_action_working_days' => 3])
        ->and($list[1]['numbers']['resolution_days'])->toBe(5)
        ->and($list[0]['version_id'])->toBe(DB::scalar('SELECT sla.policy_version_for(NULL, false)'));
});

it('publishes a version with a reason and a fresh step-up, and shows it in force and in the history', function () {
    $category = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('slp_water', 'Synthetic category') RETURNING id");
    slpStepUp($this->admin);
    $default = $this->policies->publish($this->admin, null, 'standard', ['late_days' => 5, 'half_time_pct' => 40], '  '.SLP_REASON.'  ');
    slpStepUp($this->admin);
    $water = $this->policies->publish($this->admin, $category, 'urgent', ['first_response_working_days' => 1], SLP_REASON, '10.0.0.5');

    $list = $this->policies->list($this->officer);
    expect(array_map(fn (array $p): array => [$p['category_key'], $p['priority'], $p['version'], $p['version_id']], $list))->toBe([
        [null, 'standard', 2, $default],
        [null, 'urgent', 1, $list[1]['version_id']],
        ['slp_water', 'urgent', 1, $water],
    ])
        ->and([$list[0]['reason'], $list[0]['published_by_name'], $list[0]['numbers']['late_days'], $list[0]['numbers']['half_time_pct'], $list[0]['numbers']['resolution_days']])
        ->toBe([SLP_REASON, 'Admin Slp', 5, 40, 21])
        ->and($list[2]['category_id'])->toBe($category)
        ->and($list[2]['numbers']['resolution_days'])->toBe(5)
        ->and(array_map(fn (array $v): array => [$v['version'], $v['reason']], $this->policies->versions($this->officer, $list[0]['policy_id'])))
        ->toBe([[2, SLP_REASON], [1, null]])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'sla.policy_published' AND data->>'reason' = ?", [SLP_REASON]))->toBe(2);
});

it('refuses a publisher who is not an administrator, or has no fresh step-up, and spends a step-up once', function () {
    $before = slpVersions();
    slpStepUp($this->officer);
    $refused = slpThrown(fn () => $this->policies->publish($this->officer, null, 'standard', [], SLP_REASON));
    $noStepUp = slpThrown(fn () => $this->policies->publish($this->admin, null, 'standard', [], SLP_REASON));
    slpStepUp($this->admin);
    $this->policies->publish($this->admin, null, 'standard', [], SLP_REASON);
    $again = slpThrown(fn () => $this->policies->publish($this->admin, null, 'standard', [], SLP_REASON));

    expect($refused)->toBeInstanceOf(SlaPolicyRefused::class)
        ->and($noStepUp)->toBeInstanceOf(StepUpRequired::class)
        ->and($noStepUp instanceof StepUpRequired ? $noStepUp->action : null)->toBe('sla.policy_publish')
        ->and($again)->toBeInstanceOf(StepUpRequired::class)
        ->and(slpVersions())->toBe($before + 1);
});

it('refuses a bad version and keeps the step-up for the next try', function (?string $category, string $priority, array $numbers, string $reason) {
    $before = slpVersions();
    slpStepUp($this->admin);

    expect(slpThrown(fn () => $this->policies->publish($this->admin, $category, $priority, $numbers, $reason)))
        ->toBeInstanceOf(InvalidArgumentException::class)
        ->and(slpVersions())->toBe($before);

    $this->policies->publish($this->admin, null, 'standard', [], SLP_REASON);
    expect(slpVersions())->toBe($before + 1);
})->with([
    'priority' => [null, 'normal', [], SLP_REASON],
    'unknown number' => [null, 'standard', ['ladder_days' => 3], SLP_REASON],
    'out of range' => [null, 'standard', ['late_days' => 0], SLP_REASON],
    'reminder not below at risk' => [null, 'standard', ['half_time_pct' => 75], SLP_REASON],
    'too big for a number' => [null, 'standard', ['late_days' => 70000], SLP_REASON],
    'short reason' => [null, 'standard', [], '  Too short  '],
    'unknown category' => ['00000000-0000-7000-8000-000000000000', 'standard', [], SLP_REASON],
    'not a category id' => ['water', 'standard', [], SLP_REASON],
]);

it('shows no history for an unknown policy or an id that is not one', function (string $id) {
    expect($this->policies->versions($this->officer, $id))->toBe([]);
})->with(['00000000-0000-7000-8000-000000000000', 'standard', '']);

it('keeps the reason with the step-up it spent, and refuses one without the other', function () {
    slpStepUp($this->admin);
    $id = $this->policies->publish($this->admin, null, 'urgent', [], SLP_REASON);
    $row = DB::selectOne('SELECT reason, step_up_id FROM sla.sla_policy_versions WHERE id = ?', [$id]);
    $grant = DB::selectOne('SELECT staff_user_id, action, used_at FROM access.step_up_grants WHERE id = ?', [$row->step_up_id]);

    expect([$row->reason, $grant->staff_user_id, $grant->action, $grant->used_at !== null])
        ->toBe([SLP_REASON, $this->admin->id, 'sla.policy_publish', true]);

    $insert = fn (?string $reason, ?string $grantId) => slpThrown(fn () => DB::transaction(fn () => DB::insert(
        'INSERT INTO sla.sla_policy_versions (policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days, appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel, no_reply_days_without_channel, reopen_days, at_risk_pct, extension_max_days, extension_max_count, reason, step_up_id)
         SELECT policy_id, 99, ack_paper_working_days, first_response_working_days, resolution_days, appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel, no_reply_days_without_channel, reopen_days, at_risk_pct, extension_max_days, extension_max_count, ?, ? FROM sla.sla_policy_versions WHERE id = ?',
        [$reason, $grantId, $id],
    )));

    expect($insert(SLP_REASON, null)?->getCode())->toBe('23514')
        ->and($insert(null, $row->step_up_id)?->getCode())->toBe('23514');
});
