<?php

use App\Actions\Intake\RegisterCase;
use App\Domain\Intake\Submission;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| On hold, with its review date (issue #154; domain-model.md S6, T9, T10).
| Synthetic texts only; every test is rolled back. The escalation of an
| overdue review is in SlaEscalationTest.
*/

const CHD_OFFICE_A = '00000000-0000-7000-8000-0000000005a1';
const CHD_OFFICE_B = '00000000-0000-7000-8000-0000000005b1';
const CHD_REASON = 'Synthetic: a court is hearing the same matter.';

/** A staff member with $role, who sees every case unless an office is given. */
function chdStaff(string $name, string $role, ?string $office = null): string
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return $id;
}

/** Run as $role (with $staffId for staff) and keep what it did; 'SQLSTATE …' when refused. */
function chdAs(string $role, ?string $staffId, Closure $callback): mixed
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.$role);
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId ?? '']);
        $result = $callback();
        DB::statement('RESET ROLE');
        DB::select("SELECT set_config('app.staff_id', '', true)");
        DB::commit();

        return $result;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'SQLSTATE '.$e->getCode();
    }
}

/** The local date $days from today. */
function chdDay(int $days): string
{
    return (string) DB::scalar('SELECT (sla.local_day(clock_timestamp()) + ?::integer)::text', [$days]);
}

function chdHold(string $staffId, string $caseId, ?string $reasonCode = 'court_case', ?string $publicReason = CHD_REASON, ?string $reviewOn = null): mixed
{
    $reviewOn ??= chdDay(14);

    return chdAs('gms_staff', $staffId, fn () => DB::scalar(
        "SELECT cases.put_on_hold(?::uuid, ?, ?, 'en', ?::date, '192.0.2.10'::inet)",
        [$caseId, $reasonCode, $publicReason, $reviewOn],
    ));
}

function chdForce(string $caseId, array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [...array_values($columns), $caseId]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

function chdRow(string $holdId): object
{
    return DB::selectOne('SELECT * FROM cases.holds WHERE id = ?', [$holdId]);
}

function chdState(string $caseId): string
{
    return (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$caseId]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Chd');
    $this->approver = $this->staff('Approver Chd');
    $this->officer = chdStaff('Officer Chd', 'case_officer');
    $this->supervisor = chdStaff('Supervisor Chd', 'supervisor');

    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a delayed permit.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;

    chdForce($this->case, ['state' => 'investigation', 'lead_office_id' => CHD_OFFICE_A]);
});

it('puts the case on hold with its public reason in the thread, and pauses the clock', function () {
    $hold = chdHold($this->supervisor, $this->case);

    expect($hold)->toBeString()->not->toStartWith('SQLSTATE');

    $row = chdRow($hold);
    $reason = DB::selectOne('SELECT * FROM messaging.messages WHERE id = ?', [$row->message_id]);

    expect(chdState($this->case))->toBe('on_hold')
        ->and([$row->case_id, $row->reason_code, $row->review_on, $row->placed_by, $row->ended_at, $row->outcome])
        ->toBe([$this->case, 'court_case', chdDay(14), $this->supervisor, null, null])
        ->and([$reason->author_kind, $reason->author_role, $reason->body, $reason->language])
        ->toBe(['staff', 'supervisor', CHD_REASON, 'en'])
        ->and(DB::scalar(
            "SELECT count(*) FROM sla.clock_pauses p JOIN sla.case_clocks k ON k.id = p.clock_id
             WHERE k.case_id = ? AND k.kind = 'resolution' AND p.cause = 'on_hold' AND p.to_at IS NULL",
            [$this->case],
        ))->toBe(1)
        ->and(DB::scalar(
            "SELECT data->>'reason_code' FROM audit.events WHERE case_id = ? AND action = 'case.state_changed' AND data->>'transition' = 't9' AND host(source_ip) = '192.0.2.10'",
            [$this->case],
        ))->toBe('court_case');
});

it('takes a review date from tomorrow up to 30 days ahead', function (int $days, ?string $refused) {
    $reviewOn = chdDay($days);
    $hold = chdHold($this->supervisor, $this->case, reviewOn: $reviewOn);

    expect($refused === null ? str_starts_with((string) $hold, 'SQLSTATE') : $hold)->toBe($refused ?? false)
        ->and(chdState($this->case))->toBe($refused === null ? 'on_hold' : 'investigation');
})->with([
    'today' => [0, 'SQLSTATE 22023'],
    'tomorrow' => [1, null],
    '30 days' => [30, null],
    '31 days' => [31, 'SQLSTATE 22023'],
]);

it('refuses a hold without its details', function (?string $reasonCode, ?string $publicReason, ?string $reviewOn) {
    expect(chdHold($this->supervisor, $this->case, $reasonCode, $publicReason, $reviewOn))->toBe('SQLSTATE 22023')
        ->and(chdState($this->case))->toBe('investigation');
})->with([
    'no reason code' => [null, CHD_REASON, null],
    'another reason code' => ['staff_on_leave', CHD_REASON, null],
    'no public reason' => ['court_case', null, null],
    'a blank public reason' => ['statutory_process', " \n\t", null],
    'a past review date' => ['court_case', CHD_REASON, '2026-01-01'],
]);

it('refuses a review date left out', function () {
    $result = chdAs('gms_staff', $this->supervisor, fn () => DB::scalar(
        "SELECT cases.put_on_hold(?::uuid, 'court_case', ?, 'en', NULL, NULL)",
        [$this->case, CHD_REASON],
    ));

    expect($result)->toBe('SQLSTATE 22023');
});

it('refuses a case officer, who asks the supervisor instead', function () {
    expect(chdHold($this->officer, $this->case))->toBe('SQLSTATE 42501')
        ->and(chdState($this->case))->toBe('investigation');
});

it('answers a case the supervisor cannot see as not found', function () {
    $outsider = chdStaff('Outsider Chd', 'supervisor', CHD_OFFICE_B);
    DB::update("UPDATE access.role_assignments SET scope_kind = 'office', scope_id = ? WHERE staff_user_id = ?", [CHD_OFFICE_B, $outsider]);

    expect(chdHold($outsider, $this->case))->toBe('SQLSTATE P0002');
});

it('follows the transition rules for the state', function () {
    chdForce($this->case, ['state' => 'triage']);

    expect(chdHold($this->supervisor, $this->case))->toBe('SQLSTATE 55000')
        ->and(DB::scalar('SELECT count(*) FROM cases.holds WHERE case_id = ?', [$this->case]))->toBe(0);
});

it('refuses T9 without its details through staff_transition', function () {
    $result = chdAs('gms_staff', $this->supervisor, fn () => DB::scalar(
        "SELECT cases.staff_transition(?::uuid, 'put_on_hold', 'supervisor', 'court_case')",
        [$this->case],
    ));

    expect($result)->toBe('SQLSTATE 22023')
        ->and(chdState($this->case))->toBe('investigation');
});

it('ends the hold when the case resumes or closes', function (string $state, string $outcome) {
    $hold = chdHold($this->supervisor, $this->case);
    $columns = ['state' => $state];
    if ($state === 'closed') {
        $columns += ['closure_reason' => 'withdrawn', 'closed_at' => now()];
    }
    chdForce($this->case, $columns);

    $row = chdRow($hold);
    expect($row->outcome)->toBe($outcome)
        ->and($row->ended_at)->not->toBeNull();
})->with([
    'resumed (T10)' => ['investigation', 'resumed'],
    'closed' => ['closed', 'case_closed'],
]);

it('keeps one open hold per case, and never changes or deletes one', function () {
    $hold = chdHold($this->supervisor, $this->case);
    $owner = fn (string $sql, array $bindings = []) => chdAs('gms_owner', null, fn () => DB::statement($sql, $bindings));

    expect($owner(
        "INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by)
         SELECT h.case_id, h.reason_code, messaging.append(c, 'staff', h.placed_by, 'supervisor', 'Synthetic: a second hold.', 'en', NULL), h.review_on, h.placed_by
         FROM cases.holds h JOIN cases.cases c ON c.id = h.case_id WHERE h.id = ?",
        [$hold],
    ))->toBe('SQLSTATE 23505')
        ->and($owner('UPDATE cases.holds SET review_on = review_on + 1 WHERE id = ?', [$hold]))->toBe('SQLSTATE 55000')
        ->and($owner("UPDATE cases.holds SET placed_at = placed_at - interval '1 day' WHERE id = ?", [$hold]))->toBe('SQLSTATE 55000')
        ->and($owner('UPDATE cases.holds SET ended_at = clock_timestamp() WHERE id = ?', [$hold]))->toBe('SQLSTATE 23514')
        ->and($owner('DELETE FROM cases.holds WHERE id = ?', [$hold]))->toBe('SQLSTATE 55000');

    chdForce($this->case, ['state' => 'investigation']);

    expect($owner("UPDATE cases.holds SET outcome = 'case_closed' WHERE id = ?", [$hold]))->toBe('SQLSTATE 55000');
});

it('holds its rules in the table too', function (string $reasonCode, string $reviewOn) {
    $hold = chdHold($this->supervisor, $this->case);

    expect(chdAs('gms_owner', null, fn () => DB::statement(
        "INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by)
         SELECT h.case_id, ?, messaging.append(c, 'staff', h.placed_by, 'supervisor', 'Synthetic: another hold.', 'en', NULL), ?::date, h.placed_by
         FROM cases.holds h JOIN cases.cases c ON c.id = h.case_id WHERE h.id = ?",
        [$reasonCode, $reviewOn, $hold],
    )))->toBe('SQLSTATE 23514');
})->with([
    'another reason code' => fn () => ['staff_on_leave', chdDay(5)],
    'a review date 31 days ahead' => fn () => ['court_case', chdDay(31)],
]);

it('puts a case on hold again after it resumed', function () {
    $first = chdHold($this->supervisor, $this->case);
    chdForce($this->case, ['state' => 'investigation']);
    $second = chdHold($this->supervisor, $this->case);
    chdForce($this->case, ['state' => 'investigation']);

    expect(DB::select('SELECT outcome FROM cases.holds WHERE case_id = ? ORDER BY placed_at', [$this->case]))
        ->toEqual([(object) ['outcome' => 'resumed'], (object) ['outcome' => 'resumed']])
        ->and($second)->not->toBe($first);
});

it('shows holds only to staff who see the case', function () {
    chdHold($this->supervisor, $this->case);
    $outsider = chdStaff('Outsider Chd', 'case_officer', CHD_OFFICE_B);
    DB::update("UPDATE access.role_assignments SET scope_kind = 'office', scope_id = ? WHERE staff_user_id = ?", [CHD_OFFICE_B, $outsider]);
    $count = fn (string $role, ?string $staff) => chdAs($role, $staff, fn () => DB::scalar('SELECT count(*) FROM cases.holds'));

    expect($count('gms_staff', $this->officer))->toBe(1)
        ->and($count('gms_staff', $outsider))->toBe(0)
        ->and($count('gms_citizen', null))->toBe('SQLSTATE 42501');
});
