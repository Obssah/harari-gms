<?php

use App\Actions\Analytics\RefreshCaseFacts;
use App\Actions\Analytics\ShowExecutiveDashboard;
use App\Domain\Analytics\DashboardRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| The executive dashboard (C17; issue #246; data-model.md §3.8; Q91).
| Synthetic cases only, written straight into the tables with the
| triggers off, so each test sets exactly the facts it counts.
*/

function exdStaff(string $name, string $role, string $scopeKind = 'region', ?string $scopeId = null, ?string $validTo = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from, valid_to) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $role, $scopeKind, $scopeId, test()->granter, test()->approver, '2020-01-01 00:00:00+00', $validTo],
    );

    return StaffUser::query()->findOrFail($id);
}

/**
 * @param  array<string, mixed>  $columns
 */
function exdCase(array $columns = []): string
{
    static $n = 0;
    $n++;
    $columns += [
        'reference' => sprintf('GMS-2026-%06d', 900000 + $n),
        'created_at' => '2026-03-10 09:00:00+03',
        'state' => 'registered',
        'channel' => 'web',
        'lead_office_id' => test()->officeA,
    ];
    if ($columns['state'] === 'closed') {
        $columns += ['closed_at' => '2026-03-20 09:00:00+03', 'closure_reason' => 'resolved'];
    }

    DB::statement('SET LOCAL session_replication_role = replica');
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases ('.implode(', ', array_keys($columns)).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).') RETURNING id',
        array_values($columns),
    );
    DB::statement('SET LOCAL session_replication_role = origin');

    return $id;
}

/** $count cases with the same columns. */
function exdCases(int $count, array $columns = []): void
{
    for ($i = 0; $i < $count; $i++) {
        exdCase($columns);
    }
}

function exdClock(string $caseId, int $generation, ?bool $met): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::insert(
        "INSERT INTO sla.case_clocks (case_id, kind, generation, policy_version_id, started_at, original_due_at, due_at, stopped_at, met_original)
         VALUES (?, 'resolution', ?, gen_random_uuid(), '2026-03-10', '2026-04-10', '2026-04-10', ?, ?)",
        [$caseId, $generation, $met === null ? null : '2026-03-20', $met],
    );
    DB::statement('SET LOCAL session_replication_role = origin');
}

function exdRate(string $caseId, int $score): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::insert('INSERT INTO cases.ratings (case_id, score) VALUES (?, ?)', [$caseId, $score]);
    DB::statement('SET LOCAL session_replication_role = origin');
}

/** @return list<array<string, mixed>> */
function exdShow(StaffUser $user, string $from = '2026-03-01', string $to = '2026-03-31', string $by = 'region'): array
{
    app(RefreshCaseFacts::class)->handle();

    return test()->asRole('gms_staff', $user->id, fn () => app(ShowExecutiveDashboard::class)->handle($user, $from, $to, $by))['cells'];
}

/** @return array<string, mixed> */
function exdCell(array $cells, string $group, string $month = '2026-03-01'): array
{
    foreach ($cells as $cell) {
        if ($cell['group'] === $group && $cell['month'] === $month) {
            return $cell;
        }
    }
    throw new RuntimeException("No cell {$group} {$month}");
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Exd');
    $this->approver = $this->staff('Approver Exd');
    DB::statement('DELETE FROM directory.offices');
    DB::statement('DELETE FROM directory.woredas');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-EXD-A', 'Synthetic office A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-EXD-B', 'Synthetic office B') RETURNING id");
    $this->officeC = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-EXD-C', 'Synthetic office C', false) RETURNING id");
    $this->woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('WOR-EXD', 'Synthetic woreda', 'urban') RETURNING id");
    $this->viewer = exdStaff('Viewer Exd', 'president_office_viewer');
    $this->head = exdStaff('Head Exd', 'office_head', 'office', $this->officeA);
});

it('keeps one fact per case, with no text, no identity and only the month', function () {
    $open = exdCase(['woreda_id' => $this->woreda, 'description' => 'Synthetic text.', 'description_language' => 'en', 'escalation_level' => 3]);
    $closed = exdCase(['state' => 'closed', 'channel' => 'sms', 'appeal_count' => 1, 'created_at' => '2026-03-31 22:30:00+00', 'closed_at' => '2026-04-19 23:30:00+00']);
    exdCase(['state' => 'closed', 'closure_reason' => 'merged', 'primary_case_id' => $open]);
    exdClock($closed, 1, false);
    exdClock($closed, 2, true);
    exdRate($closed, 4);

    $built = app(RefreshCaseFacts::class)->handle();
    $facts = DB::select('SELECT * FROM analytics.case_facts ORDER BY month');
    $columns = DB::select("SELECT column_name FROM information_schema.columns WHERE table_schema = 'analytics' AND table_name = 'case_facts' ORDER BY ordinal_position");
    $key = (string) DB::scalar("SELECT encode(sha256(k.salt || uuid_send(?::uuid)), 'hex') FROM analytics.fact_key k", [$open]);

    expect($built)->toBe(2)
        ->and(array_column($columns, 'column_name'))->toBe(['case_key', 'month', 'woreda_id', 'office_id', 'category_id', 'channel', 'state',
            'closed', 'days_to_close', 'on_time', 'appealed', 'rating', 'at_l3', 'appeal_upheld'])
        ->and((array) $facts[0])->toEqual(['case_key' => $key, 'month' => '2026-03-01', 'woreda_id' => $this->woreda, 'office_id' => $this->officeA,
            'category_id' => null, 'channel' => 'web', 'state' => 'registered', 'closed' => false, 'days_to_close' => null, 'on_time' => null,
            'appealed' => false, 'rating' => null, 'at_l3' => true, 'appeal_upheld' => false])
        ->and($facts[1]->month)->toBe('2026-04-01')
        ->and($facts[1]->closed)->toBeTrue()
        ->and($facts[1]->days_to_close)->toBe(19)
        ->and($facts[1]->on_time)->toBeTrue()
        ->and($facts[1]->appealed)->toBeTrue()
        ->and($facts[1]->rating)->toBe(4)
        ->and($facts[1]->at_l3)->toBeFalse()
        ->and($facts[1]->channel)->toBe('sms')
        ->and($facts[0]->case_key)->not->toBe(hash('sha256', $open))
        ->and(DB::scalar("SELECT count(*) FROM analytics.case_facts WHERE case_key = encode(sha256(uuid_send(?::uuid)), 'hex')", [$open]))->toBe(0)
        ->and(DB::scalar('SELECT facts FROM analytics.facts_built'))->toBe(2);
});

it('rebuilds the facts each time, with the same key for the same case', function () {
    $case = exdCase();
    app(RefreshCaseFacts::class)->handle();
    $first = DB::scalar('SELECT case_key FROM analytics.case_facts');
    $firstBuilt = DB::scalar('SELECT built_at FROM analytics.facts_built');
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE cases.cases SET state = 'closed', closed_at = '2026-03-12 09:00:00+03', closure_reason = 'withdrawn' WHERE id = ?", [$case]);
    DB::statement('SET LOCAL session_replication_role = origin');
    exdCase();

    expect(app(RefreshCaseFacts::class)->handle())->toBe(2)
        ->and(DB::scalar('SELECT count(*) FROM analytics.case_facts'))->toBe(2)
        ->and(DB::scalar('SELECT closed FROM analytics.case_facts WHERE case_key = ?', [$first]))->toBeTrue()
        ->and(DB::scalar('SELECT days_to_close FROM analytics.case_facts WHERE case_key = ?', [$first]))->toBe(2)
        ->and(DB::scalar('SELECT count(*) FROM analytics.facts_built'))->toBe(1)
        ->and(DB::scalar('SELECT built_at > ?::timestamptz FROM analytics.facts_built', [$firstBuilt]))->toBeTrue();
});

it('hides every count under 5, zero included, and shows 5 and more', function () {
    exdCases(5, ['escalation_level' => 3]);
    exdCases(4, ['created_at' => '2026-04-02 09:00:00+03']);

    app(RefreshCaseFacts::class)->handle();
    $built = DB::scalar('SELECT built_at FROM analytics.facts_built');
    $result = $this->asRole('gms_staff', $this->viewer->id, fn () => app(ShowExecutiveDashboard::class)->handle($this->viewer, '2026-02-15', '2026-04-30', 'region'));
    $cells = $result['cells'];

    expect($result['built_at'])->toBe($built)
        ->and(array_column($cells, 'month'))->toBe(['2026-02-01', '2026-03-01', '2026-04-01'])
        ->and(exdCell($cells, 'region', '2026-02-01'))->toMatchArray(['filed' => null, 'still_open' => null, 'at_l3' => null])
        ->and(exdCell($cells, 'region', '2026-03-01'))->toMatchArray(['filed' => 5, 'still_open' => 5, 'at_l3' => 5])
        ->and(exdCell($cells, 'region', '2026-04-01'))->toMatchArray(['filed' => null, 'still_open' => null, 'at_l3' => null]);
});

it('gives every office a row, and hides one more when only one would be hidden', function () {
    exdCases(7);
    exdCases(6, ['lead_office_id' => $this->officeB]);
    exdCases(2, ['lead_office_id' => $this->officeC]);

    $one = exdShow($this->viewer, by: 'office');
    exdCases(1, ['lead_office_id' => $this->officeC, 'state' => 'closed']);
    $other = exdShow($this->viewer, by: 'office');

    expect(array_column($one, 'group'))->toEqualCanonicalizing([$this->officeA, $this->officeB, $this->officeC])
        ->and(exdCell($one, $this->officeA)['filed'])->toBe(7)
        ->and(exdCell($one, $this->officeB)['filed'])->toBeNull()
        ->and(exdCell($one, $this->officeC)['filed'])->toBeNull()
        ->and(exdCell($one, $this->officeA)['still_open'])->toBe(7)
        ->and(exdCell($one, $this->officeB)['still_open'])->toBeNull()
        ->and(exdCell($other, $this->officeC)['still_open'])->toBeNull()
        ->and(exdCell($other, $this->officeB)['still_open'])->toBeNull();
});

it('hides no more when two or more are hidden already', function () {
    $officeD = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-EXD-D', 'Synthetic office D') RETURNING id");
    exdCases(7);
    exdCases(6, ['lead_office_id' => $this->officeB]);
    exdCases(2, ['lead_office_id' => $this->officeC]);
    exdCases(3, ['lead_office_id' => $officeD, 'escalation_level' => 3]);

    $cells = exdShow($this->viewer, by: 'office');

    expect(exdCell($cells, $this->officeA)['filed'])->toBe(7)
        ->and(exdCell($cells, $this->officeB)['filed'])->toBe(6)
        ->and(exdCell($cells, $this->officeC)['filed'])->toBeNull()
        ->and(exdCell($cells, $officeD)['filed'])->toBeNull()
        ->and(array_column($cells, 'at_l3'))->toBe([null, null, null, null]);
});

it('hides the smallest at L3 count when only one would be hidden', function () {
    exdCases(9, ['escalation_level' => 3]);
    exdCases(6, ['lead_office_id' => $this->officeB, 'escalation_level' => 3]);
    exdCases(5, ['lead_office_id' => $this->officeC, 'escalation_level' => 3]);
    exdCases(5, ['lead_office_id' => $this->officeC]);

    $at = fn (array $cells): array => array_map(fn (string $office) => exdCell($cells, $office)['at_l3'], [$this->officeA, $this->officeB, $this->officeC]);

    expect($at(exdShow($this->viewer, by: 'office')))->toBe([9, 6, 5]);

    exdCases(5, ['lead_office_id' => (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-EXD-E', 'Synthetic office E') RETURNING id")]);

    expect($at(exdShow($this->viewer, by: 'office')))->toBe([9, 6, null]);
});

it('shows a rate only over 5 cases or more', function () {
    foreach ([true, true, true, true, false] as $i => $met) {
        $case = exdCase(['state' => 'closed', 'closed_at' => sprintf('2026-03-%02d 09:00:00+03', 11 + $i * 2), 'appeal_count' => $i === 0 ? 1 : 0]);
        exdClock($case, 1, $met);
        exdRate($case, [5, 4, 4, 3, 2][$i]);
    }
    $cells = exdShow($this->viewer);
    $five = exdCell($cells, 'region');

    exdCases(1, ['lead_office_id' => $this->officeB, 'state' => 'closed']);
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::statement('DELETE FROM cases.ratings WHERE score = 2');
    DB::statement('DELETE FROM sla.case_clocks WHERE met_original = false');
    DB::statement('SET LOCAL session_replication_role = origin');
    $four = exdCell(exdShow($this->viewer), 'region');

    expect($five)->toMatchArray(['filed' => 5, 'still_open' => null, 'on_time_rate' => 0.8, 'median_days' => 5.0, 'appeal_rate' => 0.2, 'mean_rating' => 3.6])
        ->and($four)->toMatchArray(['filed' => 6, 'on_time_rate' => null, 'median_days' => 6.0, 'appeal_rate' => 0.167, 'mean_rating' => null]);
});

it('shows an office head only their offices', function () {
    exdCases(6, ['channel' => 'paper']);
    exdCases(8, ['lead_office_id' => $this->officeB, 'channel' => 'paper', 'woreda_id' => $this->woreda]);
    exdCases(5, ['woreda_id' => $this->woreda]);

    $offices = exdShow($this->head, by: 'office');
    $region = exdShow($this->head);
    $channels = exdShow($this->head, by: 'channel');
    $woredas = exdShow($this->head, by: 'woreda');

    expect(array_column($offices, 'group'))->toBe([$this->officeA])
        ->and($offices[0]['filed'])->toBe(11)
        ->and($region[0]['filed'])->toBe(11)
        ->and(exdCell($channels, 'paper')['filed'])->toBe(6)
        ->and(exdCell($channels, 'web')['filed'])->toBe(5)
        ->and(exdCell($woredas, $this->woreda)['filed'])->toBe(5)
        ->and(exdCell(exdShow($this->viewer), 'region')['filed'])->toBe(19);
});

it('lists every channel and every woreda', function () {
    $channels = exdShow($this->viewer, by: 'channel');
    $woredas = exdShow($this->viewer, from: '2026-01-01', by: 'woreda');

    expect(array_column($channels, 'group'))->toBe(['app', 'assisted', 'paper', 'sms', 'telegram', 'web'])
        ->and(array_column($woredas, 'group'))->toBe([$this->woreda, $this->woreda, $this->woreda])
        ->and(array_column($woredas, 'month'))->toBe(['2026-01-01', '2026-02-01', '2026-03-01']);
});

it('refuses anyone but the viewer and an office head in force', function () {
    $refused = [
        exdStaff('Officer Exd', 'case_officer'),
        exdStaff('Supervisor Exd', 'supervisor', 'office', $this->officeA),
        exdStaff('Auditor Exd', 'auditor'),
        exdStaff('Office Viewer Exd', 'president_office_viewer', 'office', $this->officeA),
        exdStaff('Region Head Exd', 'office_head'),
        exdStaff('Former Viewer Exd', 'president_office_viewer', validTo: '2021-01-01 00:00:00+00'),
    ];
    $disabled = exdStaff('Disabled Viewer Exd', 'president_office_viewer');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled->id]);
    $refused[] = $disabled;

    foreach ($refused as $user) {
        expect(fn () => $this->asRole('gms_staff', $user->id, fn () => app(ShowExecutiveDashboard::class)->handle($user, '2026-03-01', '2026-03-31', 'region')))
            ->toThrow(DashboardRefused::class);
    }
    $state = $this->asRole('gms_staff', null, function (): string {
        try {
            DB::select("SELECT * FROM analytics.dashboard('2026-03-01', '2026-03-31', 'region')");

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    });
    expect($state)->toBe('42501');
});

it('refuses a range that is not 1 to 24 months, or an unknown grouping', function () {
    $show = fn (string $from, ?string $to, ?string $by) => $this->asRole('gms_staff', $this->viewer->id, function () use ($from, $to, $by): string {
        try {
            DB::select('SELECT * FROM analytics.dashboard(?::date, ?::date, ?)', [$from, $to, $by]);

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    });

    expect($show('2026-03-01', '2026-02-28', 'region'))->toBe('22023')
        ->and($show('2026-03-31', '2026-03-01', 'region'))->toBe('')
        ->and($show('2024-01-01', '2025-12-31', 'region'))->toBe('')
        ->and($show('2024-01-01', '2026-01-01', 'region'))->toBe('22023')
        ->and($show('2026-03-01', '2026-03-31', 'category'))->toBe('22023')
        ->and($show('2026-03-01', null, 'region'))->toBe('22023')
        ->and($show('2026-03-01', '2026-03-31', null))->toBe('22023')
        ->and(fn () => $this->asRole('gms_staff', $this->viewer->id, fn () => app(ShowExecutiveDashboard::class)->handle($this->viewer, '2026-03-01', '2026-02-01', 'region')))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->asRole('gms_staff', $this->viewer->id, fn () => app(ShowExecutiveDashboard::class)->handle($this->viewer, 'March', '2026-02-01', 'region')))
        ->toThrow(InvalidArgumentException::class)
        ->and(count(exdShow($this->viewer, '2024-01-01', '2025-12-31')))->toBe(24);
});

it('lets each role reach only its own function, and nobody the tables', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);

    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit'] as $role) {
        expect($can($role, 'analytics.dashboard(date, date, text)'))->toBe($role === 'gms_staff', $role)
            ->and($can($role, 'analytics.refresh_case_facts()'))->toBe($role === 'gms_worker', $role);
        foreach (['analytics.case_facts', 'analytics.fact_key', 'analytics.facts_built'] as $table) {
            expect(DB::scalar("SELECT has_table_privilege(?, ?, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE')", [$role, $table]))->toBeFalse("{$role} {$table}");
        }
    }
    expect(DB::scalar("SELECT has_schema_privilege('gms_staff', 'analytics', 'USAGE')"))->toBeTrue()
        ->and(DB::scalar("SELECT has_schema_privilege('gms_citizen', 'analytics', 'USAGE')"))->toBeFalse()
        ->and($this->asRole('gms_worker', null, fn () => app(RefreshCaseFacts::class)->handle()))->toBe(0);
});

it('refuses a fact that breaks its rules', function () {
    $insert = function (string $values): string {
        try {
            DB::transaction(fn () => DB::statement("INSERT INTO analytics.case_facts (case_key, month, state, closed, days_to_close, appealed, rating, at_l3) VALUES {$values}"));

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    };
    $key = str_repeat('ab', 32);

    expect($insert("('{$key}', '2026-03-01', 'registered', false, NULL, false, NULL, false)"))->toBe('')
        ->and($insert("('ABC', '2026-03-01', 'registered', false, NULL, false, NULL, false)"))->toBe('23514')
        ->and($insert("('{$key}0', '2026-03-01', 'registered', false, NULL, false, NULL, false)"))->toBe('23514')
        ->and($insert("('".str_repeat('cd', 32)."', '2026-03-02', 'registered', false, NULL, false, NULL, false)"))->toBe('23514')
        ->and($insert("('".str_repeat('cd', 32)."', '2026-03-01', 'closed', true, NULL, false, NULL, false)"))->toBe('23514')
        ->and($insert("('".str_repeat('cd', 32)."', '2026-03-01', 'registered', false, 3, false, NULL, false)"))->toBe('23514')
        ->and($insert("('".str_repeat('cd', 32)."', '2026-03-01', 'closed', true, -1, false, NULL, false)"))->toBe('23514')
        ->and($insert("('".str_repeat('cd', 32)."', '2026-03-01', 'closed', true, 3, false, 6, false)"))->toBe('23514')
        ->and($insert("('".str_repeat('cd', 32)."', '2026-03-01', 'closed', true, 3, false, 0, false)"))->toBe('23514')
        ->and($insert("('".str_repeat('cd', 32)."', '2026-03-01', 'closed', true, 3, false, NULL, true)"))->toBe('23514')
        ->and($insert("('".str_repeat('cd', 32)."', '2026-03-01', 'closed', true, 3, false, 5, false)"))->toBe('');
});

it('rebuilds the facts from the nightly command', function () {
    exdCases(3);

    expect(Artisan::call('gms:analytics-refresh'))->toBe(0)
        ->and(Artisan::output())->toContain('Rebuilt 3 case facts.')
        ->and(DB::scalar('SELECT count(*) FROM analytics.case_facts'))->toBe(3);
});

it('keeps L3 for open cases only, and on time for the resolution clock only', function () {
    $closedAtL3 = exdCase(['state' => 'closed', 'escalation_level' => 3]);
    exdCase(['escalation_level' => 2]);
    exdClock($closedAtL3, 1, true);
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::insert(
        "INSERT INTO sla.case_clocks (case_id, kind, generation, policy_version_id, started_at, original_due_at, due_at, stopped_at, met_original)
         VALUES (?, 'first_response', 3, gen_random_uuid(), '2026-03-10', '2026-03-12', '2026-03-12', '2026-03-13', false)",
        [$closedAtL3],
    );
    DB::statement('SET LOCAL session_replication_role = origin');

    app(RefreshCaseFacts::class)->handle();

    expect(DB::select('SELECT closed, at_l3, on_time FROM analytics.case_facts ORDER BY closed'))->toEqual([
        (object) ['closed' => false, 'at_l3' => false, 'on_time' => null],
        (object) ['closed' => true, 'at_l3' => false, 'on_time' => true],
    ]);
});

it('refuses a key or a count that breaks its rules', function () {
    exdCase();
    app(RefreshCaseFacts::class)->handle();
    $state = function (string $sql): string {
        try {
            DB::transaction(fn () => DB::statement($sql));

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    };

    expect($state("UPDATE analytics.fact_key SET salt = '\\x00'"))->toBe('23514')
        ->and($state('UPDATE analytics.fact_key SET salt = sha256(salt)'))->toBe('')
        ->and($state('UPDATE analytics.facts_built SET facts = -1'))->toBe('23514')
        ->and($state('UPDATE analytics.facts_built SET facts = 0'))->toBe('');
});

it('counts the facts of the last rebuild', function () {
    exdCase();
    app(RefreshCaseFacts::class)->handle();
    exdCases(2);
    app(RefreshCaseFacts::class)->handle();

    expect(DB::scalar('SELECT facts FROM analytics.facts_built'))->toBe(3);
});

it('hides a median over fewer than 5 closed cases and a rate over fewer than 5 filed', function () {
    exdCases(4, ['state' => 'closed', 'appeal_count' => 1]);
    exdCases(1);
    exdCases(4, ['state' => 'closed', 'appeal_count' => 1, 'created_at' => '2026-04-02 09:00:00+03', 'closed_at' => '2026-04-20 09:00:00+03']);

    $cells = exdShow($this->viewer, to: '2026-04-30');

    expect(exdCell($cells, 'region'))->toMatchArray(['filed' => 5, 'median_days' => null, 'appeal_rate' => 0.8])
        ->and(exdCell($cells, 'region', '2026-04-01'))->toMatchArray(['filed' => null, 'median_days' => null, 'appeal_rate' => null]);
});

it('hides one more count per month, and orders the cells by month then group', function () {
    foreach (['2026-03-10 09:00:00+03', '2026-04-10 09:00:00+03'] as $at) {
        exdCases(7, ['created_at' => $at]);
        exdCases(6, ['lead_office_id' => $this->officeB, 'created_at' => $at]);
        exdCases(2, ['lead_office_id' => $this->officeC, 'created_at' => $at]);
    }

    $cells = exdShow($this->viewer, to: '2026-04-30', by: 'office');
    $groups = [$this->officeA, $this->officeB, $this->officeC];
    sort($groups);

    expect(array_map(fn (array $c): string => $c['month'].' '.$c['group'], $cells))
        ->toBe([...array_map(fn ($g) => "2026-03-01 {$g}", $groups), ...array_map(fn ($g) => "2026-04-01 {$g}", $groups)])
        ->and(array_column($cells, 'filed'))->toBe(array_map(fn (array $c) => $c['group'] === $this->officeA ? 7 : null, $cells));
});

it('refuses a missing from month', function () {
    $state = $this->asRole('gms_staff', $this->viewer->id, function (): string {
        try {
            DB::select("SELECT * FROM analytics.dashboard(NULL, '2026-03-31', 'region')");

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    });

    expect($state)->toBe('22023');
});
