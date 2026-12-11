<?php

use App\Actions\Cases\TransitionCase;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/*
| The reopen period of T22 (issue #184; domain-model.md T22;
| sla-escalation.md §1). Synthetic staff and cases only.
*/

function rpSupervisor(string $name): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'supervisor', 'region', ?, ?)",
        [$id, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

/** A case closed in error $daysAgo days ago. */
function rpClosed(string $reference, int $daysAgo): string
{
    $id = test()->case($reference, null);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = 'closed', closure_reason = 'no_response', closed_at = now() - make_interval(days => ?),
                state_changed_at = now() - make_interval(days => ?) WHERE id = ?",
        [$daysAgo, $daysAgo, $id],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** T22 with a fresh step-up grant; the grant's id is put in $grant. */
function rpReopen(StaffUser $user, string $caseId, ?string &$grant = null): string
{
    $grant = (string) StaffContext::run($user->id, fn () => DB::scalar("SELECT access.record_step_up('case.reopen_case', ?::uuid)", [$caseId]));

    return (new TransitionCase)->handle($user, $caseId, CaseAction::ReopenCase, 'supervisor', 'closed_in_error');
}

/** A newer standard policy version with this reopen period, for cases registered from now on. */
function rpPolicy(int $reopenDays): void
{
    DB::insert(
        "INSERT INTO sla.sla_policy_versions (policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
            appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel, no_reply_days_without_channel, reopen_days,
            at_risk_pct, extension_max_days, extension_max_count)
         SELECT v.policy_id, v.version + 1, v.ack_paper_working_days, v.first_response_working_days, v.resolution_days,
            v.appeal_days, v.rating_window_days, v.transfer_cap, v.no_reply_days_with_channel, v.no_reply_days_without_channel, ?,
            v.at_risk_pct, v.extension_max_days, v.extension_max_count
         FROM sla.sla_policy_versions v JOIN sla.sla_policies p ON p.id = v.policy_id
         WHERE p.category_id IS NULL AND p.priority = 'standard'
         ORDER BY v.version DESC LIMIT 1",
        [$reopenDays],
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rp');
    $this->approver = $this->staff('Approver Rp');
    $this->supervisor = rpSupervisor('Supervisor Rp');
});

it('reopens within 90 days of closure, and refuses after, before the step-up is spent', function () {
    $recent = rpClosed('GMS-2019-001401', 89);
    $old = rpClosed('GMS-2019-001402', 91);

    expect(rpReopen($this->supervisor, $recent, $used))->toBe('T22')
        ->and(function () use ($old, &$grant) {
            rpReopen($this->supervisor, $old, $grant);
        })->toThrow(TransitionNotAllowed::class);

    expect(DB::scalar('SELECT used_at IS NOT NULL FROM access.step_up_grants WHERE id = ?', [$used]))->toBeTrue()
        ->and(DB::scalar('SELECT used_at IS NULL FROM access.step_up_grants WHERE id = ?', [$grant]))->toBeTrue()
        ->and(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$old]))->toBe('closed');
});

it('takes the period from the policy version the case was registered with', function () {
    $before = rpClosed('GMS-2019-001403', 31);
    rpPolicy(30);
    $after = rpClosed('GMS-2019-001404', 31);
    $inTime = rpClosed('GMS-2019-001405', 29);

    expect(fn () => rpReopen($this->supervisor, $after))->toThrow(TransitionNotAllowed::class)
        ->and(rpReopen($this->supervisor, $inTime))->toBe('T22')
        ->and(rpReopen($this->supervisor, $before))->toBe('T22');
});

it('falls back to 90 days for a case with no policy version', function () {
    $window = fn (string $row): int => (int) DB::scalar("SELECT extract(day FROM cases.reopen_window({$row}))");

    rpPolicy(45);
    $versioned = rpClosed('GMS-2019-001406', 10);

    expect($window("jsonb_populate_record(NULL::cases.cases, '{}')"))->toBe(90)
        ->and($window("(SELECT c FROM cases.cases c WHERE c.id = '{$versioned}')"))->toBe(45);
});

it('reports a case the person cannot see as not found, whatever its period', function () {
    $old = rpClosed('GMS-2019-001409', 400);
    $excluded = rpSupervisor('Supervisor Excluded Rp');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$old, $excluded->id]);

    expect(fn () => rpReopen($excluded, $old))->toThrow(CaseNotFound::class);
});
