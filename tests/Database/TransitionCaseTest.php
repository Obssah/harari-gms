<?php

use App\Actions\Cases\TransitionCase;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\CaseState;
use App\Domain\Cases\ClosureReason;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use Illuminate\Support\Facades\DB;

/*
| TransitionCase turns the database's refusals into exceptions the staff
| site can show (issue #62). The enums match the database's lists.
*/

function tcStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Tc');
    $this->approver = $this->staff('Approver Tc');
    $this->triage = tcStaff('Triage Tc', 'triage_officer');
    $this->supervisor = tcStaff('Supervisor Tc', 'supervisor');
    $this->case = $this->case('GMS-2019-000601', null);
    $this->action = new TransitionCase;
});

it('changes the state and returns the transition code', function () {
    expect($this->action->handle($this->triage, $this->case, CaseAction::StartTriage, 'triage_officer', sourceIp: '10.20.0.6'))->toBe('T2')
        ->and(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->case]))->toBe('triage')
        ->and((int) DB::scalar("SELECT count(*) FROM audit.events WHERE case_id = ? AND action = 'case.state_changed'", [$this->case]))->toBe(1);
});

it('passes the closure reason through', function () {
    $this->action->handle($this->triage, $this->case, CaseAction::CloseEarly, 'triage_officer', 'out_of_scope', ClosureReason::NotAccepted);

    expect(DB::scalar('SELECT closure_reason FROM cases.cases WHERE id = ?', [$this->case]))->toBe('not_accepted');
});

it('turns each refusal into its exception', function () {
    expect(fn () => $this->action->handle($this->triage, $this->case, CaseAction::AcceptCase, 'triage_officer'))
        ->toThrow(TransitionNotAllowed::class)
        ->and(fn () => $this->action->handle($this->supervisor, $this->case, CaseAction::StartTriage, 'triage_officer'))
        ->toThrow(TransitionRefused::class)
        ->and(fn () => $this->action->handle($this->triage, $this->case, CaseAction::CloseEarly, 'triage_officer'))
        ->toThrow(InvalidArgumentException::class);

    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->triage->id]);
    expect(fn () => $this->action->handle($this->triage, $this->case, CaseAction::StartTriage, 'triage_officer'))
        ->toThrow(CaseNotFound::class);
});

it('asks for a step-up when the action needs one', function () {
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'no_response', closed_at = now() WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    try {
        $this->action->handle($this->supervisor, $this->case, CaseAction::ReopenCase, 'supervisor', 'closed_in_error');
        $this->fail('expected a step-up request');
    } catch (StepUpRequired $e) {
        expect($e->action)->toBe('case.reopen_case')
            ->and($e->caseId)->toBe($this->case);
    }
});

it('matches the database: states, closure reasons and actions', function () {
    $check = fn (string $name): string => (string) DB::scalar(
        'SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = ?', [$name]);
    $values = fn (string $def): array => (preg_match_all("/'([a-z_]+)'::text/", $def, $m) ? $m[1] : []);

    $actions = array_map(fn (object $r): string => $r->action, DB::select('SELECT DISTINCT action FROM cases.transition_rules ORDER BY action'));
    $enumActions = array_map(fn (CaseAction $a): string => $a->value, CaseAction::cases());
    sort($enumActions);

    expect($values($check('cases_state_known')))->toBe(array_map(fn (CaseState $s): string => $s->value, CaseState::cases()))
        ->and($values($check('cases_closure_reason_known')))->toBe(array_map(fn (ClosureReason $r): string => $r->value, ClosureReason::cases()))
        ->and($actions)->toBe($enumActions);

    $stepUp = array_map(fn (object $r): string => $r->action, DB::select('SELECT DISTINCT action FROM cases.transition_rules WHERE needs_step_up ORDER BY action'));
    $needed = array_values(array_map(
        fn (CaseAction $a): string => $a->value,
        array_filter(CaseAction::cases(), fn (CaseAction $a): bool => $a->needsStepUp()),
    ));
    sort($needed);
    expect($stepUp)->toBe($needed)
        ->and($needed)->toBe(['approve_resolution', 'dismiss_appeal', 'merge_case', 'reopen_case', 'uphold_appeal']);
});
