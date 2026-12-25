<?php

use App\Actions\Cases\ListCategoryChanges;
use App\Actions\Cases\SetCategory;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Setting a case's category (T3; issue #1165; Q306). Synthetic staff,
| offices, categories, cases and texts only. The case's lead office is A.
*/

const CGY_OFFICE_A = '00000000-0000-7000-8000-0000000011a1';
const CGY_OFFICE_B = '00000000-0000-7000-8000-0000000011b1';
const CGY_WATER = '00000000-0000-7000-8000-0000000011c1';
const CGY_ROADS = '00000000-0000-7000-8000-0000000011c2';
const CGY_CLOSED = '00000000-0000-7000-8000-0000000011c3';
const CGY_PARENT = '00000000-0000-7000-8000-0000000011c4';
const CGY_CHILD = '00000000-0000-7000-8000-0000000011c5';
const CGY_REASON = 'Synthetic: the filer writes about a road, not about water.';

/** A staff member with one role, scoped to one office or to the region (null). */
function cgyStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function cgySet(StaffUser $user, string $category, string $reason = '', ?string $case = null): string
{
    return (new SetCategory)->handle($user, $case ?? test()->case, $category, $reason, '192.0.2.70');
}

function cgyCategory(?string $case = null): ?string
{
    $id = DB::scalar('SELECT category_id FROM cases.cases WHERE id = ?', [$case ?? test()->case]);

    return $id === null ? null : (string) $id;
}

/** Move a case to a state, as the state machine would. */
function cgyMove(string $case, string $state): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = now(), closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $state === 'closed' ? 'resolved' : null, $state === 'closed' ? now() : null, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function cgyState(string $sql, array $bindings = [], ?string $role = null): string
{
    DB::beginTransaction();
    try {
        if ($role !== null) {
            DB::statement('SET LOCAL ROLE '.$role);
        }
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cgy');
    $this->approver = $this->staff('Approver Cgy');
    foreach ([CGY_OFFICE_A => 'OFF-CGY-A', CGY_OFFICE_B => 'OFF-CGY-B'] as $id => $code) {
        DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, ?, 'Synthetic office')", [$id, $code]);
    }
    DB::insert(
        "INSERT INTO config.categories (id, key, name, active, parent_id) VALUES
           (?, 'cgy_water', 'Synthetic water', true, NULL),
           (?, 'cgy_roads', 'Synthetic roads', true, NULL),
           (?, 'cgy_closed', 'Synthetic closed', false, NULL),
           (?, 'cgy_land', 'Synthetic land', true, NULL)",
        [CGY_WATER, CGY_ROADS, CGY_CLOSED, CGY_PARENT],
    );
    DB::insert("INSERT INTO config.categories (id, key, name, parent_id) VALUES (?, 'cgy_permits', 'Synthetic permits', ?)", [CGY_CHILD, CGY_PARENT]);

    $this->case = $this->case('GMS-2019-116501', CGY_OFFICE_A);
    cgyMove($this->case, 'triage');
    $this->triage = cgyStaff('Triage Cgy', 'triage_officer');
    $this->supervisor = cgyStaff('Supervisor Cgy', 'supervisor', CGY_OFFICE_A);
});

it('sets the first category without a reason, changes it with one, and audits both without text', function () {
    $first = cgySet($this->triage, CGY_WATER);
    expect(cgyCategory())->toBe(CGY_WATER);

    $second = cgySet($this->supervisor, CGY_ROADS, "  \n".CGY_REASON."\n ");
    expect(cgyCategory())->toBe(CGY_ROADS)
        ->and(array_map(fn (object $r): array => (array) $r, DB::select(
            'SELECT id, from_category_id, to_category_id, reason, changed_by, changed_role FROM cases.category_changes ORDER BY changed_at, id'
        )))->toBe([
            ['id' => $first, 'from_category_id' => null, 'to_category_id' => CGY_WATER, 'reason' => null, 'changed_by' => $this->triage->id, 'changed_role' => 'triage_officer'],
            ['id' => $second, 'from_category_id' => CGY_WATER, 'to_category_id' => CGY_ROADS, 'reason' => CGY_REASON, 'changed_by' => $this->supervisor->id, 'changed_role' => 'supervisor'],
        ]);

    $events = DB::select(
        "SELECT action, actor_kind, actor_ref, actor_role, case_id, subject, data::text AS data, source_ip::text AS ip FROM audit.events
         WHERE action = 'case.category_set' ORDER BY id"
    );
    expect(array_map(fn (object $e): array => ['data' => json_decode($e->data, true)] + (array) $e, $events))->toBe([
        ['data' => ['to' => CGY_WATER, 'from' => null], 'action' => 'case.category_set', 'actor_kind' => 'staff', 'actor_ref' => $this->triage->id, 'actor_role' => 'triage_officer',
            'case_id' => $this->case, 'subject' => 'cases.category_changes:'.$first, 'ip' => '192.0.2.70/32'],
        ['data' => ['to' => CGY_ROADS, 'from' => CGY_WATER], 'action' => 'case.category_set', 'actor_kind' => 'staff', 'actor_ref' => $this->supervisor->id, 'actor_role' => 'supervisor',
            'case_id' => $this->case, 'subject' => 'cases.category_changes:'.$second, 'ip' => '192.0.2.70/32'],
    ]);
});

it('lets triage, the independent queue and supervisors and above set it, and no one else', function () {
    foreach (['case_officer', 'translator', 'auditor', 'intake_clerk'] as $role) {
        expect(fn () => cgySet(cgyStaff("Refused {$role}", $role), CGY_WATER))->toThrow(TransitionRefused::class);
    }
    expect(cgyCategory())->toBeNull();

    foreach (SetCategory::ROLES as $i => $role) {
        $change = cgySet(cgyStaff("Setter {$role}", $role), $i % 2 === 0 ? CGY_WATER : CGY_ROADS, CGY_REASON);
        expect(DB::scalar('SELECT changed_role FROM cases.category_changes WHERE id = ?', [$change]))->toBe($role);
    }
    expect(DB::scalar('SELECT count(*) FROM cases.category_changes'))->toBe(count(SetCategory::ROLES));
});

it('works only on a case the person can see', function () {
    $elsewhere = cgyStaff('Supervisor B Cgy', 'supervisor', CGY_OFFICE_B);
    $excluded = cgyStaff('Triage Excluded Cgy', 'triage_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    expect(fn () => cgySet($elsewhere, CGY_WATER))->toThrow(CaseNotFound::class)
        ->and(fn () => cgySet($excluded, CGY_WATER))->toThrow(CaseNotFound::class)
        ->and(cgyCategory())->toBeNull();
});

it('asks a reason of 10 to 2000 characters to change a category, and checks one given for the first', function () {
    expect(fn () => cgySet($this->triage, CGY_WATER, 'Too short'))->toThrow(InvalidArgumentException::class, 'The reason has 10 to 2000 characters.');
    cgySet($this->triage, CGY_WATER, '   ');
    expect(cgyCategory())->toBe(CGY_WATER);

    expect(fn () => cgySet($this->triage, CGY_ROADS))->toThrow(InvalidArgumentException::class, 'Changing the category needs a reason of 10 to 2000 characters.')
        ->and(fn () => cgySet($this->triage, CGY_ROADS, 'Too short'))->toThrow(InvalidArgumentException::class, 'Changing the category needs')
        ->and(fn () => cgySet($this->triage, CGY_ROADS, str_repeat('a', 2001)))->toThrow(InvalidArgumentException::class, 'Changing the category needs')
        ->and(cgyCategory())->toBe(CGY_WATER);

    cgySet($this->triage, CGY_ROADS, str_repeat('a', 2000));
    expect(cgyCategory())->toBe(CGY_ROADS);
});

it('takes only a category the citizen site offers', function (string $category) {
    expect(fn () => cgySet($this->triage, $category))->toThrow(InvalidArgumentException::class)
        ->and(cgyCategory())->toBeNull()
        ->and(DB::scalar('SELECT count(*) FROM cases.category_changes'))->toBe(0);
})->with([
    'closed' => CGY_CLOSED,
    'with an active child' => CGY_PARENT,
    'unknown' => '00000000-0000-7000-8000-0000000011ff',
    'not an id' => 'water',
]);

it('takes a category under another one', function () {
    cgySet($this->triage, CGY_CHILD);

    expect(cgyCategory())->toBe(CGY_CHILD)
        ->and((new ListCategoryChanges)->handle($this->triage, $this->case))->toMatchArray([
            ['from' => null, 'to' => 'Synthetic land › Synthetic permits', 'reason' => null, 'by' => 'Triage Cgy', 'role' => 'triage_officer',
                'at' => (string) DB::scalar('SELECT changed_at FROM cases.category_changes')],
        ]);
});

it('refuses the category the case has already', function () {
    cgySet($this->triage, CGY_WATER);

    expect(fn () => cgySet($this->triage, CGY_WATER, CGY_REASON))->toThrow(TransitionNotAllowed::class, 'The case has this category already.')
        ->and(DB::scalar('SELECT count(*) FROM cases.category_changes'))->toBe(1);
});

it('changes the category on an open case', function (string $state) {
    cgyMove($this->case, $state);

    cgySet($this->supervisor, CGY_WATER);
    expect(cgyCategory())->toBe(CGY_WATER);
})->with(['registered', 'triage', 'assigned', 'investigation', 'awaiting_citizen', 'on_hold', 'pending_approval', 'appeal']);

it('never changes the category once the case is resolved or closed', function (string $state) {
    cgyMove($this->case, $state);

    expect(fn () => cgySet($this->supervisor, CGY_WATER))->toThrow(TransitionNotAllowed::class, 'The category changes only on an open case.')
        ->and(cgyCategory())->toBeNull();
})->with(['resolved', 'closed']);

it('leaves the deadline as it was until a supervisor confirms the clock change', function () {
    cgyMove($this->case, 'investigation');
    DB::insert("INSERT INTO sla.sla_policies (category_id, priority) VALUES (?, 'standard')", [CGY_WATER]);
    DB::insert(
        "INSERT INTO sla.sla_policy_versions (policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
            appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel, no_reply_days_without_channel, reopen_days,
            at_risk_pct, extension_max_days, extension_max_count, created_at)
         SELECT p.id, 1, 3, 3, 10, 30, 14, 2, 14, 28, 90, 75, 21, 2, now() - interval '1 day'
         FROM sla.sla_policies p WHERE p.category_id = ?",
        [CGY_WATER],
    );
    $version = (string) DB::scalar('SELECT sla_policy_version_id FROM cases.cases WHERE id = ?', [$this->case]);
    $due = (string) DB::scalar("SELECT due_at::text FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'", [$this->case]);
    $waiting = fn (): mixed => StaffContext::run($this->supervisor->id, fn (): mixed => DB::scalar('SELECT sla.clock_change_waiting(?::uuid)', [$this->case]));
    expect($waiting())->toBeFalse();

    cgySet($this->supervisor, CGY_WATER);

    expect(DB::scalar('SELECT sla_policy_version_id FROM cases.cases WHERE id = ?', [$this->case]))->toBe($version)
        ->and(DB::scalar("SELECT due_at::text FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'", [$this->case]))->toBe($due)
        ->and($waiting())->toBeTrue();
});

it('keeps the changes as written, and lets no runtime role write them or set a category by hand', function () {
    $change = cgySet($this->triage, CGY_WATER);

    expect(cgyState('UPDATE cases.category_changes SET changed_role = ? WHERE id = ?', ['supervisor', $change]))->toBe('55000')
        ->and(cgyState('UPDATE cases.category_changes SET reason = ? WHERE id = ?', [CGY_REASON, $change]))->toBe('55000')
        ->and(cgyState('DELETE FROM cases.category_changes WHERE id = ?', [$change]))->toBe('55000')
        ->and(cgyState(
            "INSERT INTO cases.category_changes (case_id, to_category_id, changed_by, changed_role) VALUES (?, ?, ?, 'supervisor')",
            [$this->case, CGY_ROADS, $this->triage->id], 'gms_staff',
        ))->toBe('42501')
        ->and(cgyState('SELECT cases.set_case_category(?::uuid, ?::uuid, NULL, NULL)', [$this->case, CGY_ROADS], 'gms_citizen'))->toBe('42501')
        ->and(cgyState('SELECT cases.set_case_category(?::uuid, ?::uuid, NULL, NULL)', [$this->case, CGY_ROADS], 'gms_worker'))->toBe('42501')
        ->and(cgyState('SELECT count(*) FROM cases.category_changes', [], 'gms_citizen'))->toBe('42501')
        ->and(cgyState('SELECT count(*) FROM cases.category_changes', [], 'gms_staff'))->toBe('');
});
