<?php

use App\Actions\Audit\ListCaseAuditTrail;
use App\Actions\Audit\RecordCaseView;
use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The case audit trail tab and case views (issue #394; screen C05g;
| FM-094; Q156). Synthetic staff and cases only. The case's lead office
| is A.
*/

const TRL_OFFICE_A = '00000000-0000-7000-8000-0000000039c1';
const TRL_OFFICE_B = '00000000-0000-7000-8000-0000000039d1';

/** A staff member with one role, scoped to one office or to the region (null). */
function trlStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** An event on the case, written as the owner. */
function trlEvent(string $kind, ?string $ref, ?string $role, string $action, ?string $case = null): int
{
    DB::statement(
        "SELECT audit.append(?, ?::uuid, ?, ?, ?::uuid, 'cases.cases:x', '{\"secret\": \"kept\"}'::jsonb, NULL)",
        [$kind, $ref, $role, $action, $case ?? test()->case],
    );

    return (int) DB::scalar('SELECT max(id) FROM audit.events');
}

/** @return list<array{id: int, occurred_at: string, actor_kind: string, actor_ref: ?string, actor_name: ?string, actor_role: ?string, action: string}> */
function trlList(StaffUser $user, ?int $before = null, int $limit = 50, ?string $case = null): array
{
    return (new ListCaseAuditTrail)->handle($user, $case ?? test()->case, $before, $limit);
}

/** The SQLSTATE of a statement as a role, in its own savepoint; '' when it passes. */
function trlState(string $sql, array $bindings, string $role, ?string $staffId = null): string
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.$role);
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId ?? '']);
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Trl');
    $this->approver = $this->staff('Approver Trl');
    foreach ([TRL_OFFICE_A => 'OFF-TRL-A', TRL_OFFICE_B => 'OFF-TRL-B'] as $id => $code) {
        DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, ?, 'Synthetic office')", [$id, $code]);
    }
    $this->case = $this->case('GMS-2019-003951', TRL_OFFICE_A);
    $this->officer = trlStaff('Officer Trl', 'case_officer', TRL_OFFICE_A);
});

it('records each opening of a case as case.viewed, with the role and address and no data', function () {
    (new RecordCaseView)->handle($this->officer, $this->case, '192.0.2.51');
    (new RecordCaseView)->handle($this->officer, $this->case);

    $events = DB::select("SELECT actor_kind, actor_ref, actor_role, case_id, subject, data, source_ip::text AS ip FROM audit.events WHERE action = 'case.viewed' ORDER BY id");
    expect(array_map(fn (object $e): array => (array) $e, $events))->toBe([
        ['actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => 'case_officer', 'case_id' => $this->case,
            'subject' => 'cases.cases:'.$this->case, 'data' => '{}', 'ip' => '192.0.2.51/32'],
        ['actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => 'case_officer', 'case_id' => $this->case,
            'subject' => 'cases.cases:'.$this->case, 'data' => '{}', 'ip' => null],
    ]);
});

it('records the first listed role the viewer holds, or none', function (string $role) {
    $viewer = trlStaff("Viewer {$role} Trl", $role);
    (new RecordCaseView)->handle($viewer, $this->case);

    expect(DB::scalar("SELECT actor_role FROM audit.events WHERE action = 'case.viewed'"))->toBe($role);
})->with(['supervisor', 'office_head', 'triage_officer', 'independent_queue_handler', 'appellate_officer', 'grievance_office_head',
    'intake_clerk', 'translator', 'auditor', 'dpo', 'president_office_viewer']);

it('records the earliest listed role when the viewer holds several, and none for an unlisted role', function () {
    foreach (['auditor', 'supervisor'] as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'region', NULL, ?, ?)",
            [$this->officer->id, $role, $this->granter, $this->approver],
        );
    }
    (new RecordCaseView)->handle($this->officer, $this->case);
    $admin = trlStaff('Admin Trl', 'administrator');
    (new RecordCaseView)->handle($admin, $this->case);

    expect(DB::select("SELECT actor_ref, actor_role FROM audit.events WHERE action = 'case.viewed' ORDER BY id"))->sequence(
        fn ($e) => $e->toEqual((object) ['actor_ref' => $this->officer->id, 'actor_role' => 'case_officer']),
        fn ($e) => $e->toEqual((object) ['actor_ref' => $admin->id, 'actor_role' => null]),
    );
});

it('records no view of a case the person cannot see, or a tombstoned one', function () {
    $elsewhere = trlStaff('Officer B Trl', 'case_officer', TRL_OFFICE_B);
    $excluded = trlStaff('Supervisor Excluded Trl', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    expect(fn () => (new RecordCaseView)->handle($elsewhere, $this->case))->toThrow(CaseNotFound::class)
        ->and(fn () => (new RecordCaseView)->handle($excluded, $this->case))->toThrow(CaseNotFound::class)
        ->and(fn () => trlList($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => trlList($excluded))->toThrow(CaseNotFound::class);

    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->case]);

    expect(fn () => (new RecordCaseView)->handle($this->officer, $this->case))->toThrow(CaseNotFound::class)
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'case.viewed'"))->toBe(0);
});

it('lists the case events newest first, with who acted and no data, subject or address', function () {
    $citizen = trlEvent('citizen', null, null, 'case.filed');
    $staff = trlEvent('staff', $this->officer->id, 'case_officer', 'case.accepted');
    $system = trlEvent('system', $this->officer->id, null, 'sla.breached');
    trlEvent('system', null, null, 'sla.breached', $this->case('GMS-2019-003952', TRL_OFFICE_A));

    $trail = trlList($this->officer);
    expect(array_column($trail, 'id'))->toBe([$system, $staff, $citizen])
        ->and($trail[1])->toMatchArray([
            'actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_name' => 'Officer Trl', 'actor_role' => 'case_officer', 'action' => 'case.accepted',
        ])
        ->and(array_keys($trail[1]))->toBe(['id', 'occurred_at', 'actor_kind', 'actor_ref', 'actor_name', 'actor_role', 'action'])
        ->and($trail[0])->toMatchArray(['actor_kind' => 'system', 'actor_ref' => $this->officer->id, 'actor_name' => null, 'action' => 'sla.breached'])
        ->and($trail[2])->toMatchArray(['actor_kind' => 'citizen', 'actor_ref' => null, 'actor_name' => null, 'actor_role' => null])
        ->and($trail[2]['occurred_at'])->not->toBeEmpty();

    $columns = DB::select("SELECT parameter_name FROM information_schema.parameters p JOIN information_schema.routines r USING (specific_schema, specific_name)
        WHERE r.routine_schema = 'audit' AND r.routine_name = 'case_trail' AND p.parameter_mode = 'OUT' ORDER BY p.ordinal_position");
    expect(array_column($columns, 'parameter_name'))->toBe(['id', 'occurred_at', 'actor_kind', 'actor_ref', 'actor_name', 'actor_role', 'action']);
});

it('pages through the trail with before and limit', function () {
    $ids = [];
    foreach (range(1, 5) as $n) {
        $ids[] = trlEvent('citizen', null, null, 'case.step'.$n);
    }

    expect(array_column(trlList($this->officer, limit: 2), 'id'))->toBe([$ids[4], $ids[3]])
        ->and(array_column(trlList($this->officer, $ids[3], 2), 'id'))->toBe([$ids[2], $ids[1]])
        ->and(array_column(trlList($this->officer, $ids[1], 2), 'id'))->toBe([$ids[0]])
        ->and(trlList($this->officer, $ids[0], 2))->toBe([]);
});

it('holds a page to 1 to 200 events', function () {
    foreach (range(1, 3) as $n) {
        trlEvent('citizen', null, null, 'case.step'.$n);
    }

    expect(trlList($this->officer, limit: 1))->toHaveCount(1)
        ->and(trlList($this->officer, limit: ListCaseAuditTrail::MAX_PAGE))->toHaveCount(3)
        ->and(fn () => trlList($this->officer, limit: 0))->toThrow(InvalidArgumentException::class, 'A page holds 1 to 200 events.')
        ->and(fn () => trlList($this->officer, limit: 201))->toThrow(InvalidArgumentException::class)
        ->and(trlState('SELECT * FROM audit.case_trail(?::uuid, NULL, NULL)', [$this->case], 'gms_staff', $this->officer->id))->toBe('22023');
});

it('gives the functions only to gms_staff', function () {
    foreach (['gms_citizen', 'gms_worker'] as $role) {
        expect(trlState('SELECT audit.record_case_view(?::uuid, NULL)', [$this->case], $role))->toBe('42501')
            ->and(trlState('SELECT * FROM audit.case_trail(?::uuid, NULL, 50)', [$this->case], $role))->toBe('42501');
    }

    expect(trlState('SELECT audit.record_case_view(?::uuid, NULL)', [$this->case], 'gms_staff', $this->officer->id))->toBe('')
        ->and(trlState('SELECT * FROM audit.case_trail(?::uuid, NULL, 50)', [$this->case], 'gms_staff', $this->officer->id))->toBe('')
        ->and(DB::scalar("SELECT has_function_privilege('public', 'audit.record_case_view(uuid, inet)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'audit.case_trail(uuid, bigint, integer)', 'EXECUTE')"))->toBeFalse();
});
