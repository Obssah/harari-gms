<?php

use App\Actions\Analytics\RefreshCaseFacts;
use App\Actions\Analytics\ShowOfficeScorecards;
use App\Domain\Analytics\DashboardRefused;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Office scorecards (C18; issue #311; Q116). Synthetic cases only, written
| straight into the tables with the triggers off, so each test sets exactly
| the facts it counts.
*/

function oscStaff(string $name, string $role, string $scopeKind = 'region', ?string $scopeId = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, $role, $scopeKind, $scopeId, test()->granter, test()->approver, '2020-01-01 00:00:00+00'],
    );

    return StaffUser::query()->findOrFail($id);
}

/**
 * $count cases at $office, filed in March 2026 unless the columns say otherwise.
 *
 * @param  array<string, mixed>  $columns
 * @return list<string>
 */
function oscCases(int $count, string $office, array $columns = []): array
{
    static $n = 0;
    $ids = [];
    DB::statement('SET LOCAL session_replication_role = replica');
    for ($i = 0; $i < $count; $i++) {
        $n++;
        $row = $columns + [
            'reference' => sprintf('GMS-2026-%06d', 800000 + $n),
            'created_at' => '2026-03-10 09:00:00+03',
            'state' => 'registered',
            'channel' => 'web',
            'lead_office_id' => $office,
        ];
        if ($row['state'] === 'closed') {
            $row += ['closed_at' => '2026-03-20 09:00:00+03', 'closure_reason' => 'resolved'];
        }
        $ids[] = (string) DB::scalar(
            'INSERT INTO cases.cases ('.implode(', ', array_keys($row)).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).') RETURNING id',
            array_values($row),
        );
    }
    DB::statement('SET LOCAL session_replication_role = origin');

    return $ids;
}

function oscClock(string $caseId, bool $met): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::insert(
        "INSERT INTO sla.case_clocks (case_id, kind, generation, policy_version_id, started_at, original_due_at, due_at, stopped_at, met_original)
         VALUES (?, 'resolution', 1, gen_random_uuid(), '2026-03-10', '2026-04-10', '2026-04-10', '2026-03-20', ?)",
        [$caseId, $met],
    );
    DB::statement('SET LOCAL session_replication_role = origin');
}

function oscRate(string $caseId, int $score): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::insert('INSERT INTO cases.ratings (case_id, score) VALUES (?, ?)', [$caseId, $score]);
    DB::statement('SET LOCAL session_replication_role = origin');
}

function oscAppeal(string $caseId, ?string $decision): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update('UPDATE cases.cases SET appeal_count = 1 WHERE id = ?', [$caseId]);
    DB::insert(
        "INSERT INTO cases.appeals (case_id, grounds_code, appellate_officer_id, decision, decided_at) VALUES (?, 'unfair', ?, ?, CASE WHEN ?::text IS NULL THEN NULL ELSE now() END)",
        [$caseId, $decision === null ? null : test()->granter, $decision, $decision],
    );
    DB::statement('SET LOCAL session_replication_role = origin');
}

/** A corrective action at $office, due $due; closed as $status on $closedOn at $closedTime (Addis Ababa) when given. */
function oscAction(string $office, string $due, string $status = 'open', ?string $closedOn = null, string $closedTime = '12:00'): void
{
    DB::insert(
        "INSERT INTO cases.corrective_actions (office_id, root_cause_code, title, details, owner_id, due_on, status, outcome, opened_by, closed_by, closed_at)
         VALUES (?, 'osc_cause', 'Synthetic: an action', 'Synthetic: what is to be done.', ?, ?::date, ?,
                 CASE WHEN ? = 'open' THEN NULL ELSE 'Synthetic: the outcome.' END, ?,
                 CASE WHEN ? = 'open' THEN NULL ELSE ?::uuid END,
                 (?::date + ?::time) AT TIME ZONE 'Africa/Addis_Ababa')",
        [$office, test()->granter, $due, $status, $status, test()->granter, $status, test()->granter, $closedOn, $closedTime],
    );
}

/** @return array{built_at: ?string, offices: list<array<string, mixed>>} */
function oscShow(StaffUser $user, string $from = '2026-03-01', string $to = '2026-03-31'): array
{
    app(RefreshCaseFacts::class)->handle();

    return test()->asRole('gms_staff', $user->id, fn () => app(ShowOfficeScorecards::class)->handle($user, $from, $to));
}

/** @return array<string, mixed> */
function oscRow(array $result, string $office): array
{
    foreach ($result['offices'] as $row) {
        if ($row['office_id'] === $office) {
            return $row;
        }
    }
    throw new RuntimeException("No row for {$office}");
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Osc');
    $this->approver = $this->staff('Approver Osc');
    DB::statement('DELETE FROM directory.offices');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-OSC-A', 'Synthetic office A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-OSC-B', 'Synthetic office B') RETURNING id");
    $this->officeC = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-OSC-C', 'Synthetic office C', false) RETURNING id");
    $this->viewer = oscStaff('Viewer Osc', 'president_office_viewer');
    $this->head = oscStaff('Head Osc', 'office_head', 'office', $this->officeA);
    DB::insert("INSERT INTO config.root_causes (code, kind, label) VALUES ('osc_cause', 'service', 'Synthetic: a cause')");
});

it('keeps whether an appeal was upheld in the facts', function () {
    [$upheld, $dismissed, $pending, $none] = oscCases(4, $this->officeA);
    oscAppeal($upheld, 'upheld');
    oscAppeal($dismissed, 'dismissed');
    oscAppeal($pending, null);

    app(RefreshCaseFacts::class)->handle();
    $key = fn (string $id): string => (string) DB::scalar("SELECT encode(sha256(k.salt || uuid_send(?::uuid)), 'hex') FROM analytics.fact_key k", [$id]);
    $fact = fn (string $id): object => DB::selectOne('SELECT appealed, appeal_upheld FROM analytics.case_facts WHERE case_key = ?', [$key($id)]);

    expect((array) $fact($upheld))->toBe(['appealed' => true, 'appeal_upheld' => true])
        ->and((array) $fact($dismissed))->toBe(['appealed' => true, 'appeal_upheld' => false])
        ->and((array) $fact($pending))->toBe(['appealed' => true, 'appeal_upheld' => false])
        ->and((array) $fact($none))->toBe(['appealed' => false, 'appeal_upheld' => false]);

    $e = null;
    try {
        DB::transaction(fn () => DB::update('UPDATE analytics.case_facts SET appeal_upheld = true WHERE case_key = ?', [$key($none)]));
    } catch (QueryException $caught) {
        $e = $caught;
    }
    expect($e?->getCode())->toBe('23514');
});

it('shows every office to the President\'s Office viewer, by name, with the figures of the period', function () {
    // a fourth office with no case, so two counts are hidden and no other needs to be
    $officeD = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-OSC-D', 'Synthetic office D') RETURNING id");
    $a = oscCases(6, $this->officeA);
    oscCases(4, $this->officeA, ['state' => 'closed']);
    oscCases(5, $this->officeA, ['created_at' => '2026-02-10 09:00:00+03']);
    oscCases(5, $this->officeA, ['created_at' => '2026-04-10 09:00:00+03']);
    oscCases(7, $this->officeB, ['state' => 'closed']);
    foreach (array_slice($a, 0, 5) as $i => $id) {
        oscClock($id, $i < 4);
        oscRate($id, $i + 1);
    }

    $result = oscShow($this->viewer);
    $row = oscRow($result, $this->officeA);

    expect(array_column($result['offices'], 'office_name'))->toBe(['Synthetic office A', 'Synthetic office B', 'Synthetic office C', 'Synthetic office D'])
        ->and(array_column($result['offices'], 'office_active'))->toBe([true, true, false, true])
        ->and(oscRow($result, $officeD)['filed'])->toBeNull()
        ->and($result['built_at'])->toBe(DB::scalar('SELECT built_at FROM analytics.facts_built'))
        ->and($row)->toMatchArray([
            'office_name' => 'Synthetic office A', 'filed' => 10, 'still_open' => 6, 'on_time_rate' => 0.8, 'mean_rating' => 3.0,
            'appeal_rate' => 0.0, 'overturn_rate' => null,
        ])
        ->and(oscRow($result, $this->officeB))->toMatchArray(['filed' => 7, 'still_open' => null, 'on_time_rate' => null, 'mean_rating' => null])
        ->and(oscRow($result, $this->officeC))->toMatchArray(['filed' => null, 'still_open' => null, 'appeal_rate' => null])
        ->and(oscRow(oscShow($this->viewer, '2026-02-01', '2026-03-31'), $this->officeA)['filed'])->toBe(15);
});

it('shows an office head only their offices', function () {
    oscCases(6, $this->officeA);
    oscCases(6, $this->officeB);
    oscCases(5, $this->officeC);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, 'office_head', 'office', ?, ?, ?, '2020-01-01')",
        [$this->head->id, $this->officeC, $this->granter, $this->approver],
    );

    $result = oscShow($this->head);

    expect(array_column($result['offices'], 'office_id'))->toBe([$this->officeA, $this->officeC])
        ->and(oscRow($result, $this->officeA)['filed'])->toBe(6);
});

it('hides counts under 5, and the smallest shown one when only one is hidden', function () {
    oscCases(5, $this->officeA);
    oscCases(9, $this->officeB);
    oscCases(4, $this->officeC);

    $result = oscShow($this->viewer);
    expect(oscRow($result, $this->officeA)['filed'])->toBeNull()
        ->and(oscRow($result, $this->officeB)['filed'])->toBe(9)
        ->and(oscRow($result, $this->officeC)['filed'])->toBeNull()
        ->and(oscRow($result, $this->officeC)['appeal_rate'])->toBeNull()
        ->and(oscRow($result, $this->officeA)['still_open'])->toBeNull()
        ->and(oscRow($result, $this->officeB)['still_open'])->toBe(9);

    // two hidden already: nothing more to hide
    oscCases(1, $this->officeA, ['created_at' => '2026-04-10 09:00:00+03']);
    oscCases(3, $this->officeB, ['created_at' => '2026-04-10 09:00:00+03']);
    $april = oscShow($this->viewer, '2026-04-01', '2026-04-30');
    expect(array_column($april['offices'], 'filed'))->toBe([null, null, null]);

    // over both months, one office is still small, so the smallest shown one is hidden too
    $both = oscShow($this->viewer, '2026-03-01', '2026-04-30');
    expect(array_column($both['offices'], 'filed'))->toBe([null, 12, null])
        ->and(oscRow($both, $this->officeB)['still_open'])->toBe(12);
});

it('hides the second count when an office head has two offices and one is small', function () {
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, 'office_head', 'office', ?, ?, ?, '2020-01-01')",
        [$this->head->id, $this->officeB, $this->granter, $this->approver],
    );
    oscCases(8, $this->officeA);
    oscCases(2, $this->officeB);

    expect(array_column(oscShow($this->head)['offices'], 'filed'))->toBe([null, null]);
});

it('shows a rate only over 5 cases or more', function () {
    $cases = oscCases(10, $this->officeA, ['state' => 'closed']);
    foreach (array_slice($cases, 0, 4) as $id) {
        oscClock($id, true);
        oscRate($id, 5);
    }

    expect(oscRow(oscShow($this->viewer), $this->officeA))->toMatchArray(['on_time_rate' => null, 'mean_rating' => null, 'appeal_rate' => 0.0]);

    oscClock($cases[4], false);
    oscRate($cases[4], 2);
    expect(oscRow(oscShow($this->viewer), $this->officeA))->toMatchArray(['on_time_rate' => 0.8, 'mean_rating' => 4.4]);
});

it('gives the overturn rate over appealed cases, from 5 appeals', function () {
    $cases = oscCases(12, $this->officeA, ['state' => 'closed']);
    oscAppeal($cases[0], 'upheld');
    oscAppeal($cases[1], 'upheld');
    oscAppeal($cases[2], 'dismissed');
    oscAppeal($cases[3], null);

    expect(oscRow(oscShow($this->viewer), $this->officeA))->toMatchArray(['appeal_rate' => 0.333, 'overturn_rate' => null]);

    oscAppeal($cases[4], 'dismissed');
    expect(oscRow(oscShow($this->viewer), $this->officeA))->toMatchArray(['appeal_rate' => 0.417, 'overturn_rate' => 0.4]);
});

it('counts the corrective actions of each office as they are', function () {
    $today = CarbonImmutable::now('Africa/Addis_Ababa');
    oscAction($this->officeA, $today->addDays(5)->toDateString());
    oscAction($this->officeA, $today->subDay()->toDateString());
    oscAction($this->officeA, $today->toDateString());
    oscAction($this->officeA, '2026-03-31', 'done', '2026-03-31');
    oscAction($this->officeA, '2026-03-30', 'done', '2026-03-31');
    oscAction($this->officeA, '2026-03-30', 'done', '2026-03-01');
    oscAction($this->officeA, '2026-03-30', 'done', '2026-04-01', '01:00');
    oscAction($this->officeA, '2026-02-01', 'done', '2026-02-28');
    oscAction($this->officeA, '2026-03-30', 'dropped', '2026-03-15');
    oscAction($this->officeA, '2026-03-30', 'dropped', '2026-04-15');
    oscAction($this->officeB, '2026-03-30', 'done', '2026-03-15');

    $result = oscShow($this->viewer);

    expect(oscRow($result, $this->officeA)['actions'])->toBe(['open' => 3, 'overdue' => 1, 'done' => 3, 'done_late' => 1, 'dropped' => 1])
        ->and(oscRow($result, $this->officeB)['actions'])->toBe(['open' => 0, 'overdue' => 0, 'done' => 1, 'done_late' => 0, 'dropped' => 0])
        ->and(oscRow($result, $this->officeC)['actions'])->toBe(['open' => 0, 'overdue' => 0, 'done' => 0, 'done_late' => 0, 'dropped' => 0])
        ->and(oscRow(oscShow($this->viewer, '2026-02-01', '2026-04-30'), $this->officeA)['actions'])
        ->toBe(['open' => 3, 'overdue' => 1, 'done' => 5, 'done_late' => 3, 'dropped' => 2]);
});

it('lets only the President\'s Office viewer or an office head in force read the scorecards', function () {
    $supervisor = oscStaff('Supervisor Osc', 'supervisor');
    $officeViewer = oscStaff('Office Viewer Osc', 'president_office_viewer', 'office', $this->officeA);
    $ended = $this->staff('Ended Osc');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from, valid_to) VALUES (?, 'president_office_viewer', 'region', ?, ?, '2020-01-01', '2021-01-01')",
        [$ended, $this->granter, $this->approver],
    );
    $disabled = oscStaff('Disabled Osc', 'president_office_viewer');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled->id]);

    foreach ([$supervisor, $officeViewer, StaffUser::query()->findOrFail($ended), $disabled] as $who) {
        expect(fn () => oscShow($who))->toThrow(DashboardRefused::class, 'Only the President\'s Office viewer or an office head reads the scorecards.');
    }
});

it('covers 1 to 12 months', function (string $from, string $to, bool $ok) {
    $run = fn () => oscShow($this->viewer, $from, $to);
    if ($ok) {
        expect($run()['offices'])->toHaveCount(3);
    } else {
        expect($run)->toThrow(InvalidArgumentException::class, 'The scorecards cover 1 to 12 months.');
    }
})->with([
    'one month' => ['2026-03-15', '2026-03-16', true],
    'twelve months' => ['2025-04-30', '2026-03-01', true],
    'thirteen months' => ['2025-03-31', '2026-03-01', false],
    'backwards' => ['2026-04-01', '2026-03-31', false],
    'not a date' => ['soon', '2026-03-31', false],
]);

it('refuses missing months at the database', function () {
    $e = null;
    try {
        $this->asRole('gms_staff', $this->viewer->id, fn () => DB::select('SELECT * FROM analytics.office_scorecards(NULL, ?::date)', ['2026-03-31']));
    } catch (QueryException $caught) {
        $e = $caught;
    }

    expect($e?->getCode())->toBe('22023');
});

it('grants the scorecards to staff only', function () {
    expect(DB::scalar("SELECT has_function_privilege('gms_staff', 'analytics.office_scorecards(date, date)', 'EXECUTE')"))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('gms_citizen', 'analytics.office_scorecards(date, date)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('gms_worker', 'analytics.office_scorecards(date, date)', 'EXECUTE')"))->toBeFalse();
});
