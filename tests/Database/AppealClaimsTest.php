<?php

use App\Actions\Cases\ClaimAppeal;
use App\Actions\Cases\DecideAppeal;
use App\Actions\Cases\ReassignAppeal;
use App\Domain\Cases\AppealDecision;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/*
| Claiming and reassigning appeals (issue #174; Q59). Synthetic staff and
| cases only. The case's lead office is A; appellate officers with a
| regional scope are outside it.
*/

const AC_OFFICE_A = '00000000-0000-7000-8000-0000000009a1';
const AC_OFFICE_B = '00000000-0000-7000-8000-0000000009b1';

/** A staff member with one role, scoped to one office or to the region (null). */
function acStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** A case of office A in $state, with an unclaimed appeal when it is under appeal. */
function acCase(string $reference, string $state = 'appeal'): string
{
    $id = test()->case($reference, AC_OFFICE_A);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    if ($state === 'appeal') {
        DB::insert("INSERT INTO cases.appeals (case_id, grounds_code) VALUES (?, 'unfair')", [$id]);
    }

    return $id;
}

function acClaimant(string $caseId): ?string
{
    $id = DB::scalar('SELECT appellate_officer_id FROM cases.appeals WHERE case_id = ?', [$caseId]);

    return $id === null ? null : (string) $id;
}

/** @return list<object{actor_ref: string, actor_role: string, data: string}> */
function acAudit(string $caseId, string $action): array
{
    /** @var list<object{actor_ref: string, actor_role: string, data: string}> $rows */
    $rows = DB::select('SELECT actor_ref, actor_role, data::text AS data FROM audit.events WHERE case_id = ? AND action = ? ORDER BY id', [$caseId, $action]);

    return $rows;
}

function acDismiss(StaffUser $user, string $caseId): string
{
    test()->stepUp($user->id, 'case.dismiss_appeal', $caseId);

    return (new DecideAppeal)->handle($user, $caseId, AppealDecision::Dismissed, 'decision_stands', 'Synthetic: the decision stands.', 'en');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ac');
    $this->approver = $this->staff('Approver Ac');
    $this->appellate = acStaff('Appellate Ac', 'appellate_officer');
    $this->appellate2 = acStaff('Appellate Two Ac', 'appellate_officer');
    $this->inside = acStaff('Appellate Inside Ac', 'appellate_officer', AC_OFFICE_A);
    $this->officer = acStaff('Officer Ac', 'case_officer', AC_OFFICE_A);
    $this->head = acStaff('Grievance Head Ac', 'grievance_office_head');
    $this->case = acCase('GMS-2019-001001');
});

it('lets an eligible appellate officer claim an appeal, once, and audits it', function () {
    $appeal = $this->asRole('gms_staff', null, fn () => (new ClaimAppeal)->handle($this->appellate, $this->case, '10.20.0.5'));
    expect($appeal)->toBe((string) DB::scalar('SELECT id FROM cases.appeals WHERE case_id = ?', [$this->case]));

    (new ClaimAppeal)->handle($this->appellate, $this->case);

    expect(acClaimant($this->case))->toBe($this->appellate->id)
        ->and(acAudit($this->case, 'appeal.claimed'))->toHaveCount(1)
        ->and(acAudit($this->case, 'appeal.claimed')[0])->toMatchArray(['actor_ref' => $this->appellate->id, 'actor_role' => 'appellate_officer'])
        ->and(fn () => (new ClaimAppeal)->handle($this->appellate2, $this->case))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => (new ClaimAppeal)->handle($this->appellate, $this->case))->toThrow(TransitionNotAllowed::class);
});

it('refuses a claim from someone who may not review the appeal', function () {
    $excluded = acStaff('Appellate Excluded Ac', 'appellate_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);
    $lapsed = acStaff('Appellate Lapsed Ac', 'appellate_officer');
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$lapsed->id]);
    $disabled = acStaff('Appellate Disabled Ac', 'appellate_officer');

    expect(fn () => (new ClaimAppeal)->handle($this->inside, $this->case))->toThrow(TransitionRefused::class)
        ->and(fn () => (new ClaimAppeal)->handle($this->officer, $this->case))->toThrow(TransitionRefused::class)
        ->and(fn () => (new ClaimAppeal)->handle($lapsed, $this->case))->toThrow(TransitionRefused::class)
        ->and(fn () => (new ClaimAppeal)->handle($excluded, $this->case))->toThrow(CaseNotFound::class)
        ->and(acClaimant($this->case))->toBeNull();

    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = clock_timestamp() WHERE id = ?", [$disabled->id]);
    expect(fn () => (new ClaimAppeal)->handle($disabled, $this->case))->toThrow(TransitionRefused::class);
});

it('keeps the approver of the decision from claiming its appeal', function () {
    $grant = StaffContext::run($this->appellate->id, fn () => DB::scalar("SELECT access.record_step_up('case.approve_resolution', ?::uuid)", [$this->case]));
    DB::insert(
        "INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, proposed_at, decision, decided_by, decided_at, step_up_grant_id)
         VALUES (?, 'remedied', ?, clock_timestamp(), 'approved', ?, clock_timestamp(), ?)",
        [$this->case, $this->officer->id, $this->appellate->id, $grant],
    );

    // a proposal sent back is not the decision appealed, whenever it was decided
    DB::insert(
        "INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, proposed_at, decision, decided_by, decided_at)
         VALUES (?, 'remedied', ?, clock_timestamp(), 'returned', ?, clock_timestamp() + interval '1 minute')",
        [$this->case, $this->officer->id, $this->appellate2->id],
    );

    expect(fn () => (new ClaimAppeal)->handle($this->appellate, $this->case))->toThrow(TransitionRefused::class)
        ->and((new ClaimAppeal)->handle($this->appellate2, $this->case))->toBeString();
});

it('claims only an appeal under review', function () {
    $closed = acCase('GMS-2019-001002', 'investigation');

    expect(fn () => (new ClaimAppeal)->handle($this->appellate, $closed))->toThrow(TransitionNotAllowed::class);
});

it('lets only the officer who claimed the appeal decide it', function () {
    expect(fn () => acDismiss($this->appellate, $this->case))->toThrow(TransitionRefused::class);

    (new ClaimAppeal)->handle($this->appellate, $this->case);

    expect(fn () => acDismiss($this->appellate2, $this->case))->toThrow(TransitionRefused::class)
        ->and(fn () => (new DecideAppeal)->handle($this->appellate2, $this->case, AppealDecision::Upheld, 'new_facts', officeId: AC_OFFICE_B))
        ->toThrow(TransitionRefused::class)
        ->and(acDismiss($this->appellate, $this->case))->toBe('T18');
});

it('hides the case before telling whether the appeal is claimed', function () {
    $excluded = acStaff('Appellate Hidden Ac', 'appellate_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    expect(fn () => acDismiss($excluded, $this->case))->toThrow(CaseNotFound::class);
});

it('lets the Grievance Office head hand a claimed appeal to another eligible officer', function () {
    (new ClaimAppeal)->handle($this->appellate, $this->case);

    $appeal = $this->asRole('gms_staff', null, fn () => (new ReassignAppeal)->handle($this->head, $this->case, $this->appellate2, '10.20.0.5'));
    expect($appeal)->toBeString();

    (new ReassignAppeal)->handle($this->head, $this->case, $this->appellate2);

    expect(acClaimant($this->case))->toBe($this->appellate2->id)
        ->and(json_decode(acAudit($this->case, 'appeal.reassigned')[0]->data, true))->toBe(['to' => $this->appellate2->id, 'from' => $this->appellate->id])
        ->and(acAudit($this->case, 'appeal.reassigned')[0])->toMatchArray(['actor_ref' => $this->head->id, 'actor_role' => 'grievance_office_head'])
        ->and(fn () => acDismiss($this->appellate, $this->case))->toThrow(TransitionRefused::class)
        ->and(acDismiss($this->appellate2, $this->case))->toBe('T18')
        ->and(fn () => (new ReassignAppeal)->handle($this->head, $this->case, $this->appellate))->toThrow(TransitionNotAllowed::class);
});

it('refuses a reassignment that breaks the rules', function () {
    $unclaimed = acCase('GMS-2019-001003');
    (new ClaimAppeal)->handle($this->appellate, $this->case);

    expect(fn () => (new ReassignAppeal)->handle($this->officer, $this->case, $this->appellate2))->toThrow(TransitionRefused::class)
        ->and(fn () => (new ReassignAppeal)->handle($this->head, $unclaimed, $this->appellate2))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => (new ReassignAppeal)->handle($this->head, $this->case, $this->appellate))->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new ReassignAppeal)->handle($this->head, $this->case, $this->inside))->toThrow(TransitionRefused::class)
        ->and(fn () => (new ReassignAppeal)->handle($this->head, $this->case, $this->officer))->toThrow(TransitionRefused::class)
        ->and(acClaimant($this->case))->toBe($this->appellate->id);

    // outside the lead office, but not an appellate officer
    $officerB = acStaff('Officer B Ac', 'case_officer', AC_OFFICE_B);
    $lapsed = acStaff('Appellate Lapsed Ac', 'appellate_officer');
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$lapsed->id]);
    $disabled = acStaff('Appellate Disabled Ac', 'appellate_officer');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = clock_timestamp() WHERE id = ?", [$disabled->id]);
    $excluded = acStaff('Appellate Excluded Ac', 'appellate_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    foreach ([$officerB, $lapsed, $disabled, $excluded] as $target) {
        expect(fn () => (new ReassignAppeal)->handle($this->head, $this->case, $target))->toThrow(TransitionRefused::class);
    }
    expect(acClaimant($this->case))->toBe($this->appellate->id);
});

it('keeps staff from setting the claimant directly', function () {
    expect($this->isDenied(fn () => $this->asRole('gms_staff', $this->appellate->id, fn () => DB::update(
        'UPDATE cases.appeals SET appellate_officer_id = ? WHERE case_id = ?', [$this->appellate->id, $this->case],
    ))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->appellate->id, fn () => DB::select(
            'SELECT cases.appellate_eligible(c, ?::uuid) FROM cases.cases c WHERE c.id = ?', [$this->appellate->id, $this->case],
        ))))->toBeTrue();
});
