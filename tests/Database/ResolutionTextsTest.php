<?php

use App\Actions\Cases\ListResolutionProposals;
use App\Actions\Cases\ProposeResolution;
use App\Actions\Cases\TransitionCase;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| What a resolution proposal says to the citizen (issue #236; T11-T13;
| Q86). Synthetic staff, cases and texts only.
*/

function rspStaff(string $name, string $role, string $scope = 'office'): StaffUser
{
    $id = test()->staff($name);
    $office = $scope === 'office' ? test()->office : ($scope === 'other' ? test()->otherOffice : null);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** A case of the office in $locale, routed and accepted by the officer (T3, T5). */
function rspCase(string $reference, ?string $locale = 'om'): string
{
    $case = test()->case($reference, test()->office);
    DB::update('UPDATE cases.cases SET locale = ? WHERE id = ?', [$locale, $case]);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'assigned', state_changed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.staff_id', ?, true)", [test()->officer->id]);
    DB::update("UPDATE cases.cases SET state = 'investigation', state_changed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.staff_id', '', true)");
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $case;
}

function rspPropose(
    ?StaffUser $user = null,
    string $explanation = 'We found the land office late; it has now issued your certificate.',
    string $corrective = 'The office will answer certificate requests within ten working days.',
    ?string $rootCause = 'late_service',
    ?string $case = null,
    string $role = 'case_officer',
): string {
    return app(ProposeResolution::class)->handle(
        $user ?? test()->officer, $case ?? test()->case, $role, 'remedied', $explanation, $corrective, $rootCause, '192.0.2.140',
    );
}

function rspDecide(CaseAction $action, ?string $case = null): string
{
    $case ??= test()->case;
    if ($action->needsStepUp()) {
        StaffContext::run(test()->supervisor->id, fn () => DB::select('SELECT access.record_step_up(?, ?::uuid)', [$action->stepUpAction(), $case]));
    }

    return app(TransitionCase::class)->handle(test()->supervisor, $case, $action, 'supervisor', $action === CaseAction::ReturnProposal ? 'needs_detail' : null);
}

/** Fires the deferred check now; returns its SQLSTATE, or '' when it passes. */
function rspCommitCheck(): string
{
    try {
        DB::statement('SET CONSTRAINTS cases.resolution_proposals_have_texts IMMEDIATE');
        DB::statement('SET CONSTRAINTS cases.resolution_proposals_have_texts DEFERRED');

        return '';
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function rspState(string $sql, array $bindings = []): string
{
    DB::beginTransaction();
    try {
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

function rspCaseState(?string $case = null): string
{
    return (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$case ?? test()->case]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rsp');
    $this->approver = $this->staff('Approver Rsp');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RSP-A', 'Synthetic office A') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RSP-B', 'Synthetic office B') RETURNING id");
    $this->officer = rspStaff('Officer Rsp', 'case_officer');
    $this->supervisor = rspStaff('Supervisor Rsp', 'supervisor');
    $this->case = rspCase('HR-2026-RSP01');
});

it('records the outcome, what the citizen is told in the case language, the corrective action and the root cause, with T11', function () {
    $id = rspPropose(explanation: "  We found the land office late; it has now issued your certificate.\n", corrective: "\tThe office will answer within ten working days. ");

    expect(rspCaseState())->toBe('pending_approval')
        ->and(DB::selectOne('SELECT case_id, outcome_code, citizen_explanation, explanation_locale, corrective_action, root_cause_code, proposed_by, decision FROM cases.resolution_proposals WHERE id = ?', [$id]))
        ->toEqual((object) ['case_id' => $this->case, 'outcome_code' => 'remedied',
            'citizen_explanation' => 'We found the land office late; it has now issued your certificate.', 'explanation_locale' => 'om',
            'corrective_action' => 'The office will answer within ten working days.', 'root_cause_code' => 'late_service',
            'proposed_by' => $this->officer->id, 'decision' => null])
        ->and(rspCommitCheck())->toBe('')
        ->and(DB::scalar("SELECT host(source_ip) FROM audit.events WHERE case_id = ? AND action = 'case.state_changed' AND data->>'to' = 'pending_approval'", [$this->case]))->toBe('192.0.2.140');
});

it('takes no root-cause code, and keeps the texts through approval', function () {
    $id = rspPropose(rootCause: null);
    rspDecide(CaseAction::ApproveResolution);

    expect(rspCaseState())->toBe('resolved')
        ->and(DB::selectOne('SELECT root_cause_code, decision, decided_by, citizen_explanation IS NOT NULL AS kept FROM cases.resolution_proposals WHERE id = ?', [$id]))
        ->toEqual((object) ['root_cause_code' => null, 'decision' => 'approved', 'decided_by' => $this->supervisor->id, 'kept' => true]);
});

it('lists each proposal with its texts and who proposed and decided it, oldest first', function () {
    rspPropose(explanation: 'First explanation.', corrective: 'First correction.');
    rspDecide(CaseAction::ReturnProposal);
    rspPropose(explanation: 'Second explanation.', corrective: 'Second correction.', rootCause: 'unclear_rule');

    $list = $this->asRole('gms_staff', $this->supervisor->id, fn () => app(ListResolutionProposals::class)->handle($this->supervisor, $this->case));

    expect($list)->toHaveCount(2)
        ->and($list[0])->toMatchArray(['outcome_code' => 'remedied', 'citizen_explanation' => 'First explanation.', 'explanation_locale' => 'om',
            'corrective_action' => 'First correction.', 'root_cause_code' => 'late_service', 'proposed_by' => $this->officer->id,
            'proposed_by_name' => 'Officer Rsp', 'decision' => 'returned', 'decided_by' => $this->supervisor->id, 'decided_by_name' => 'Supervisor Rsp'])
        ->and($list[1])->toMatchArray(['citizen_explanation' => 'Second explanation.', 'root_cause_code' => 'unclear_rule',
            'decision' => null, 'decided_by' => null, 'decided_by_name' => null, 'decided_at' => null]);

    $elsewhere = rspStaff('Elsewhere Rsp', 'supervisor', 'other');
    expect(fn () => $this->asRole('gms_staff', $elsewhere->id, fn () => app(ListResolutionProposals::class)->handle($elsewhere, $this->case)))
        ->toThrow(CaseNotFound::class);
});

it('needs an explanation of 1 to 4000 characters, a corrective action of 1 to 2000 and a well-formed code', function (string $explanation, string $corrective, ?string $rootCause) {
    expect(fn () => rspPropose(explanation: $explanation, corrective: $corrective, rootCause: $rootCause))->toThrow(InvalidArgumentException::class)
        ->and(rspCaseState())->toBe('investigation')
        ->and(DB::scalar('SELECT count(*) FROM cases.resolution_proposals WHERE case_id = ?', [$this->case]))->toBe(0);
})->with([
    'blank explanation' => [" \t\n", 'A correction.', null],
    'long explanation' => [str_repeat('x', 4001), 'A correction.', null],
    'blank correction' => ['An explanation.', " \r\n", null],
    'long correction' => ['An explanation.', str_repeat('x', 2001), null],
    'upper-case code' => ['An explanation.', 'A correction.', 'Late_service'],
    'code with a dash' => ['An explanation.', 'A correction.', 'late-service'],
    'code starting with a digit' => ['An explanation.', 'A correction.', '1late'],
    'empty code' => ['An explanation.', 'A correction.', ''],
    'long code' => ['An explanation.', 'A correction.', 'a'.str_repeat('b', 64)],
]);

it('takes texts at their longest', function () {
    $id = rspPropose(explanation: str_repeat('x', 4000), corrective: str_repeat('y', 2000), rootCause: 'a'.str_repeat('b', 63));

    expect(DB::selectOne('SELECT char_length(citizen_explanation) AS e, char_length(corrective_action) AS c, char_length(root_cause_code) AS r FROM cases.resolution_proposals WHERE id = ?', [$id]))
        ->toEqual((object) ['e' => 4000, 'c' => 2000, 'r' => 64]);
});

it('refuses as every transition does, and a case with no language', function () {
    $nobody = rspStaff('Supervisor Two Rsp', 'supervisor');
    $elsewhere = rspStaff('Elsewhere Officer Rsp', 'case_officer', 'other');
    $silent = rspCase('HR-2026-RSP02', null);

    expect(fn () => rspPropose($nobody, role: 'supervisor'))->toThrow(TransitionRefused::class)
        ->and(fn () => rspPropose($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => rspPropose(case: '00000000-0000-7000-8000-00000000dead'))->toThrow(CaseNotFound::class)
        ->and(fn () => rspPropose(case: $silent))->toThrow(TransitionNotAllowed::class)
        ->and(rspCaseState($silent))->toBe('investigation');

    rspPropose();
    expect(fn () => rspPropose())->toThrow(TransitionNotAllowed::class);
});

it('commits no proposal without its texts, however T11 is reached', function () {
    StaffContext::run($this->officer->id, fn () => DB::scalar(
        "SELECT cases.staff_transition(?::uuid, 'propose_resolution', 'case_officer', 'remedied', NULL, NULL, NULL, NULL)",
        [$this->case],
    ));

    expect(rspCaseState())->toBe('pending_approval')
        ->and(rspCommitCheck())->toBe('23514');
});

it('keeps what a proposal says: set once, together, while it is open', function () {
    $id = rspPropose();
    $update = fn (string $set): string => rspState("UPDATE cases.resolution_proposals SET {$set} WHERE id = ?", [$id]);

    expect($update("citizen_explanation = 'Another.'"))->toBe('55000')
        ->and($update("corrective_action = 'Another.'"))->toBe('55000')
        ->and($update("explanation_locale = 'am'"))->toBe('55000')
        ->and($update("root_cause_code = 'other'"))->toBe('55000')
        ->and($update('root_cause_code = NULL'))->toBe('55000')
        ->and($update('citizen_explanation = NULL, explanation_locale = NULL, corrective_action = NULL'))->toBe('55000');

    $codeless = rspCase('HR-2026-RSP03');
    $other = rspPropose(rootCause: null, case: $codeless);
    expect(rspState("UPDATE cases.resolution_proposals SET citizen_explanation = 'Another.' WHERE id = ?", [$other]))->toBe('55000')
        ->and(rspState("UPDATE cases.resolution_proposals SET root_cause_code = 'late' WHERE id = ?", [$other]))->toBe('55000');

    // A proposal reached without texts takes them only while it is open.
    rspDecide(CaseAction::ReturnProposal);
    $bare = (string) DB::scalar("INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by) VALUES (?, 'remedied', ?) RETURNING id", [$this->case, $this->officer->id]);
    $fill = "citizen_explanation = 'E.', explanation_locale = 'om', corrective_action = 'C.'";
    expect(rspState("UPDATE cases.resolution_proposals SET {$fill} WHERE id = ?", [$bare]))->toBe('')
        ->and(rspState("UPDATE cases.resolution_proposals SET {$fill}, root_cause_code = 'x' WHERE id = ?", [$id]))->toBe('55000')
        ->and(rspState("UPDATE cases.resolution_proposals SET root_cause_code = 'x' WHERE id = ?", [$bare]))->toBe('55000')
        // Not with a decision in the same change, nor by undoing one.
        ->and(rspState("UPDATE cases.resolution_proposals SET {$fill}, decision = 'returned', decided_by = ?, decided_at = now() WHERE id = ?", [$this->supervisor->id, $bare]))->toBe('55000')
        ->and(rspState("UPDATE cases.resolution_proposals SET {$fill}, decision = NULL, decided_by = NULL, decided_at = NULL WHERE id = ?", [$id]))->toBe('55000');

    // A proposal reached with a code and no texts keeps its code as it is.
    DB::statement('UPDATE cases.resolution_proposals SET decision = ?, decided_by = ?, decided_at = now() WHERE id = ?', ['returned', $this->supervisor->id, $bare]);
    expect(rspState("UPDATE cases.resolution_proposals SET {$fill}, decision = NULL, decided_by = NULL, decided_at = NULL WHERE id = ?", [$bare]))->toBe('55000');
    $coded = (string) DB::scalar("INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, root_cause_code) VALUES (?, 'remedied', ?, 'late') RETURNING id", [$this->case, $this->officer->id]);
    expect(rspState("UPDATE cases.resolution_proposals SET {$fill} WHERE id = ?", [$coded]))->toBe('55000');
});

it('keeps the three texts together, and the code well formed, in the table itself', function () {
    $insert = fn (string $columns, string $values): string => rspState(
        "INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, {$columns}) VALUES (?, 'remedied', ?, {$values})",
        [$this->case, $this->officer->id],
    );

    expect($insert('citizen_explanation', "'E.'"))->toBe('23514')
        ->and($insert('citizen_explanation, explanation_locale', "'E.', 'om'"))->toBe('23514')
        ->and($insert('corrective_action', "'C.'"))->toBe('23514')
        ->and($insert('citizen_explanation, corrective_action', "'E.', 'C.'"))->toBe('23514')
        ->and($insert('citizen_explanation, explanation_locale, corrective_action', "'E.', 'xx', 'C.'"))->toBe('23514')
        ->and($insert('citizen_explanation, explanation_locale, corrective_action', "' ', 'om', 'C.'"))->toBe('23514')
        ->and($insert('citizen_explanation, explanation_locale, corrective_action', "'E.', 'om', ' '"))->toBe('23514')
        ->and($insert('root_cause_code', "'Bad'"))->toBe('23514')
        ->and($insert('citizen_explanation, explanation_locale, corrective_action, root_cause_code', "'E.', 'har', 'C.', 'ok_1'"))->toBe('');
});

it('clears the texts when the case is tombstoned, and keeps the code', function () {
    $kept = rspPropose(case: rspCase('HR-2026-RSP04'));
    $id = rspPropose();
    rspDecide(CaseAction::ApproveResolution);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now(), state_changed_at = now() WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$this->case]);

    expect(DB::selectOne('SELECT citizen_explanation, explanation_locale, corrective_action, root_cause_code FROM cases.resolution_proposals WHERE id = ?', [$id]))
        ->toEqual((object) ['citizen_explanation' => null, 'explanation_locale' => null, 'corrective_action' => null, 'root_cause_code' => 'late_service'])
        ->and(rspState("UPDATE cases.resolution_proposals SET citizen_explanation = 'Back.', explanation_locale = 'om', corrective_action = 'Back.' WHERE id = ?", [$id]))->toBe('55000')
        ->and(rspState("UPDATE cases.resolution_proposals SET root_cause_code = 'other' WHERE id = ?", [$id]))->toBe('55000')
        ->and(DB::scalar('SELECT citizen_explanation IS NOT NULL FROM cases.resolution_proposals WHERE id = ?', [$kept]))->toBeTrue();
});

it('lets only staff propose this way', function () {
    $roles = "('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')";

    expect(array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r WHERE r.rolname IN {$roles} AND has_function_privilege(r.rolname, 'cases.propose_resolution(uuid, text, text, text, text, text, inet)', 'EXECUTE') ORDER BY r.rolname",
    ), 'rolname'))->toBe(['gms_staff']);
});
