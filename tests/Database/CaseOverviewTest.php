<?php

use App\Actions\Cases\ListCaseClocks;
use App\Actions\Cases\ShowCaseOverview;
use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The case workspace's Overview tab and its SLA clocks (issue #396;
| screen C05; Q157). Synthetic staff and cases only. The case's lead
| office is A.
*/

const COV_OFFICE_A = '00000000-0000-7000-8000-0000000039e1';
const COV_OFFICE_B = '00000000-0000-7000-8000-0000000039f1';

/** A staff member with one role, scoped to one office or to the region (null). */
function covStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** A case filed now, or $daysAgo days ago, as test set-up. */
function covCase(string $reference, string $filedBy = 'self', int $daysAgo = 0): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, lead_office_id, filed_by, created_at, state_changed_at)
         VALUES (?, ?, ?, now() - make_interval(days => ?), now() - make_interval(days => ?)) RETURNING id',
        [$reference, COV_OFFICE_A, $filedBy, $daysAgo, $daysAgo],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** @return array<string, mixed> */
function covShow(StaffUser $user, ?string $case = null): array
{
    return (new ShowCaseOverview)->handle($user, $case ?? test()->case);
}

/** @return list<array<string, mixed>> */
function covClocks(StaffUser $user, ?string $case = null): array
{
    return (new ListCaseClocks)->handle($user, $case ?? test()->case);
}

/** Move a case straight into a state, as test set-up. */
function covMove(string $case, string $state, ?string $closure = null): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = clock_timestamp(), closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $closure, $closure === null ? null : now(), $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** The SQLSTATE of a statement as a role, in its own savepoint; '' when it passes. */
function covState(string $sql, array $bindings, string $role, ?string $staffId = null): string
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
    $this->granter = $this->staff('Granter Cov');
    $this->approver = $this->staff('Approver Cov');
    DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, 'OFF-COV-A', 'Synthetic office A')", [COV_OFFICE_A]);
    DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, 'OFF-COV-B', 'Synthetic office B')", [COV_OFFICE_B]);
    $this->case = covCase('GMS-2019-003961');
    $this->officer = covStaff('Officer Cov', 'case_officer', COV_OFFICE_A);
});

it('shows a new case with its state beside the public stage, and no officer yet', function () {
    $overview = covShow($this->officer);

    expect($overview)->toMatchArray([
        'id' => $this->case, 'reference' => 'GMS-2019-003961', 'state' => 'registered', 'public_stage' => 'received',
        'closure_reason' => null, 'primary_case_id' => null, 'sensitivity' => 'normal', 'channel' => null, 'filed_by' => 'self',
        'identity_mode' => null, 'locale' => null, 'is_urgent' => false, 'escalation_level' => 0, 'transfer_count' => 0,
        'appeal_count' => 0, 'category_id' => null, 'lead_office_id' => COV_OFFICE_A, 'lead_office_name' => 'Synthetic office A',
        'assigned_office_id' => null, 'officer_id' => null, 'officer_name' => null, 'accepted_at' => null,
        'sla_health' => 'on_track', 'consent_missing' => false, 'duplicate_suspected' => false,
    ])
        ->and($overview['state_changed_at'])->not->toBeEmpty()
        ->and($overview['created_at'])->not->toBeEmpty()
        ->and(array_keys($overview))->toBe([
            'id', 'reference', 'state', 'public_stage', 'state_changed_at', 'closure_reason', 'primary_case_id', 'sensitivity',
            'channel', 'filed_by', 'identity_mode', 'locale', 'is_urgent', 'escalation_level', 'transfer_count', 'appeal_count',
            'category_id', 'lead_office_id', 'lead_office_name', 'assigned_office_id', 'officer_id', 'officer_name', 'accepted_at',
            'sla_health', 'consent_missing', 'duplicate_suspected', 'created_at',
        ]);
});

it('shows the officer on the open assignment only', function () {
    $earlier = covStaff('Earlier Officer Cov', 'case_officer', COV_OFFICE_A);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at, ended_at) VALUES (?, ?, ?, clock_timestamp(), clock_timestamp())',
        [$this->case, COV_OFFICE_A, $earlier->id],
    );
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [covCase('GMS-2019-003968'), COV_OFFICE_A, $earlier->id]);
    expect(covShow($this->officer))->toMatchArray(['assigned_office_id' => null, 'officer_id' => null, 'officer_name' => null]);

    DB::insert('INSERT INTO cases.assignments (case_id, office_id) VALUES (?, ?)', [$this->case, COV_OFFICE_B]);
    expect(covShow($this->officer))->toMatchArray(['assigned_office_id' => COV_OFFICE_B, 'officer_id' => null, 'officer_name' => null, 'accepted_at' => null]);

    DB::update('UPDATE cases.assignments SET officer_id = ?, accepted_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$this->officer->id, $this->case]);
    $overview = covShow($this->officer);
    expect($overview)->toMatchArray(['assigned_office_id' => COV_OFFICE_B, 'officer_id' => $this->officer->id, 'officer_name' => 'Officer Cov'])
        ->and($overview['accepted_at'])->not->toBeNull();
});

it('shows the state and stage as they move, and a closed case merged into another', function () {
    covMove($this->case, 'investigation');
    expect(covShow($this->officer))->toMatchArray(['state' => 'investigation', 'public_stage' => 'being_looked_into']);

    $primary = covCase('GMS-2019-003962');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'merged', closed_at = now(), primary_case_id = ? WHERE id = ?", [$primary, $this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect(covShow($this->officer))->toMatchArray(['state' => 'closed', 'public_stage' => 'closed', 'closure_reason' => 'merged', 'primary_case_id' => $primary]);
});

it('flags a missing consent until it is recorded', function () {
    $represented = covCase('GMS-2019-003963', 'representative');
    expect(covShow($this->officer, $represented))->toMatchArray(['filed_by' => 'representative', 'consent_missing' => true]);
    expect(covShow($this->officer)['consent_missing'])->toBeFalse();

    DB::update(
        "UPDATE identity.representations SET consent_recorded_at = now(), consent_how = 'phone', consent_recorded_by = ?, consent_recorded_role = 'case_officer' WHERE case_id = ?",
        [$this->officer->id, $represented],
    );
    expect(covShow($this->officer, $represented)['consent_missing'])->toBeFalse();
});

it('flags a duplicate suspicion until it is cleared', function () {
    $original = covCase('GMS-2019-003964');
    DB::insert(
        "INSERT INTO cases.duplicate_suspicions (case_id, original_case_id, reason, marked_by, marked_role) VALUES (?, ?, 'Same synthetic text.', ?, 'case_officer')",
        [$this->case, $original, $this->officer->id],
    );
    expect(covShow($this->officer)['duplicate_suspected'])->toBeTrue()
        ->and(covShow($this->officer, $original)['duplicate_suspected'])->toBeFalse();

    DB::update(
        "UPDATE cases.duplicate_suspicions SET cleared_by = ?, cleared_role = 'case_officer', cleared_at = clock_timestamp(), clear_reason = 'Different events.' WHERE case_id = ?",
        [$this->officer->id, $this->case],
    );
    expect(covShow($this->officer)['duplicate_suspected'])->toBeFalse();
});

it('shows the flags, counts and channel as they change, and SLA health', function () {
    $category = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('cov_roads', 'Synthetic roads') RETURNING id");
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET category_id = ? WHERE id = ?', [$category, $this->case]);
    DB::update("UPDATE cases.cases SET is_urgent = true, sensitivity = 'sensitive', channel = 'sms', identity_mode = 'confidential', locale = 'har', escalation_level = 2, transfer_count = 1, appeal_count = 1 WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    expect(covShow($this->officer))->toMatchArray([
        'is_urgent' => true, 'sensitivity' => 'sensitive', 'channel' => 'sms', 'identity_mode' => 'confidential', 'locale' => 'har',
        'escalation_level' => 2, 'transfer_count' => 1, 'appeal_count' => 1, 'category_id' => $category,
    ]);

    expect(covShow($this->officer, covCase('GMS-2019-003966', daysAgo: 60))['sla_health'])->toBe('breached');
});

it('lists the clocks with the due time, the time used and whether paused', function () {
    $clocks = covClocks($this->officer);
    $stored = DB::selectOne("SELECT id, due_at, original_due_at, started_at FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'", [$this->case]);

    expect($clocks)->toHaveCount(1)
        ->and($clocks[0])->toMatchArray([
            'kind' => 'resolution', 'generation' => 1, 'started_at' => $stored->started_at, 'original_due_at' => $stored->original_due_at,
            'due_at' => $stored->due_at, 'extension_days' => 0, 'paused' => false, 'stopped_at' => null, 'met_original' => null,
        ])
        ->and((float) $clocks[0]['used_pct'])->toBeGreaterThanOrEqual(0.0)->toBeLessThan(1.0)
        ->and(array_keys($clocks[0]))->toBe(['kind', 'generation', 'started_at', 'original_due_at', 'due_at', 'extension_days', 'used_pct', 'paused', 'stopped_at', 'met_original']);

    $this->case = covCase('GMS-2019-003967', daysAgo: 10);
    $stored = DB::selectOne("SELECT id, due_at FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'", [$this->case]);
    DB::insert("INSERT INTO sla.clock_pauses (clock_id, cause, from_at) VALUES (?, 'on_hold', now() - interval '5 days')", [$stored->id]);
    $paused = covClocks($this->officer)[0];
    $expected = DB::selectOne('SELECT sla.clock_due_at(k, now()) AS due, round(sla.clock_used_pct(k, now()), 1) AS pct FROM sla.case_clocks k WHERE id = ?', [$stored->id]);

    expect($paused['paused'])->toBeTrue()
        ->and($paused['due_at'])->toBe($expected->due)
        ->and($paused['due_at'])->not->toBe($stored->due_at)
        ->and($paused['used_pct'])->toBe($expected->pct)
        ->and((float) $paused['used_pct'])->toBeGreaterThan(1.0);

    DB::update('UPDATE sla.clock_pauses SET to_at = now() WHERE clock_id = ?', [$stored->id]);
    expect(covClocks($this->officer)[0]['paused'])->toBeFalse();
});

it('shows a stopped clock with its stored due time and no time used', function () {
    $this->case = covCase('GMS-2019-003969', daysAgo: 10);
    covMove($this->case, 'closed', 'withdrawn');
    $stored = DB::selectOne("SELECT due_at, stopped_at FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'", [$this->case]);
    DB::insert("INSERT INTO sla.clock_pauses (clock_id, cause, from_at) SELECT id, 'on_hold', now() - interval '3 days' FROM sla.case_clocks WHERE case_id = ?", [$this->case]);

    $clock = collect(covClocks($this->officer))->firstWhere('kind', 'resolution');
    expect($stored->stopped_at)->not->toBeNull()
        ->and($clock)->toMatchArray(['due_at' => $stored->due_at, 'used_pct' => null, 'paused' => false, 'stopped_at' => $stored->stopped_at])
        ->and($clock['met_original'])->toBeBool();
});

it('lists the clocks oldest first and no other case\'s', function () {
    $other = covCase('GMS-2019-003965');
    DB::insert(
        "INSERT INTO sla.case_clocks (case_id, kind, generation, policy_version_id, started_at, original_due_at, due_at)
         SELECT case_id, 'first_response', 2, policy_version_id, started_at + interval '1 hour', due_at - interval '1 day', due_at FROM sla.case_clocks WHERE case_id = ?",
        [$this->case],
    );
    DB::update("UPDATE sla.case_clocks SET extension_days = 3 WHERE case_id = ? AND kind = 'first_response'", [$this->case]);
    $second = DB::selectOne("SELECT original_due_at FROM sla.case_clocks WHERE case_id = ? AND kind = 'first_response'", [$this->case]);
    $clocks = covClocks($this->officer);

    expect(array_column($clocks, 'kind'))->toBe(['resolution', 'first_response'])
        ->and($clocks[1])->toMatchArray(['generation' => 2, 'extension_days' => 3, 'original_due_at' => $second->original_due_at])
        ->and($clocks[1]['due_at'])->not->toBe($second->original_due_at)
        ->and(covClocks($this->officer, $other))->toHaveCount(1);
});

it('shows nothing of a case the person cannot see, or a tombstoned one', function () {
    $elsewhere = covStaff('Officer B Cov', 'case_officer', COV_OFFICE_B);
    $excluded = covStaff('Supervisor Excluded Cov', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    foreach ([$elsewhere, $excluded] as $user) {
        expect(fn () => covShow($user))->toThrow(CaseNotFound::class)
            ->and(fn () => covClocks($user))->toThrow(CaseNotFound::class);
    }

    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->case]);
    expect(fn () => covShow($this->officer))->toThrow(CaseNotFound::class)
        ->and(fn () => covClocks($this->officer))->toThrow(CaseNotFound::class);
});

it('gives the functions only to gms_staff', function () {
    foreach (['gms_citizen', 'gms_worker'] as $role) {
        expect(covState('SELECT * FROM cases.case_overview(?::uuid)', [$this->case], $role))->toBe('42501')
            ->and(covState('SELECT * FROM sla.case_clock_view(?::uuid)', [$this->case], $role))->toBe('42501');
    }

    expect(covState('SELECT * FROM cases.case_overview(?::uuid)', [$this->case], 'gms_staff', $this->officer->id))->toBe('')
        ->and(covState('SELECT * FROM sla.case_clock_view(?::uuid)', [$this->case], 'gms_staff', $this->officer->id))->toBe('')
        ->and(DB::scalar("SELECT has_function_privilege('public', 'cases.case_overview(uuid)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'sla.case_clock_view(uuid)', 'EXECUTE')"))->toBeFalse();
});
