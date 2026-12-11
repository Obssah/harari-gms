<?php

use App\Actions\Cases\ClearDuplicateSuspicion;
use App\Actions\Cases\ListDuplicateSuspicions;
use App\Actions\Cases\MarkDuplicateSuspected;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Suspected duplicates (issue #224; staff-console-map.md C06
| MarkDuplicateSuspected; Q80). Synthetic staff and cases only.
*/

const DPS_OFFICE = '00000000-0000-7000-8000-000000000ee1';

const DPS_OTHER_OFFICE = '00000000-0000-7000-8000-000000000ee2';

/** A member of staff with $role, scoped to the region, or to one office. */
function dpsStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function dpsMark(StaffUser $user, string $case, string $original, string $reason = 'Same filer text, same kebele, same day.'): string
{
    return app(MarkDuplicateSuspected::class)->handle($user, $case, $original, $reason, '192.0.2.91');
}

function dpsClear(StaffUser $user, string $suspicion, string $reason = 'Different water points.'): void
{
    app(ClearDuplicateSuspicion::class)->handle($user, $suspicion, $reason, '192.0.2.92');
}

/**
 * The open suspicions of $case as $user sees them, under the staff role and its row security.
 *
 * @return list<array<string, mixed>>
 */
function dpsList(StaffUser $user, string $case): array
{
    return test()->asRole('gms_staff', $user->id, fn () => app(ListDuplicateSuspicions::class)->handle($user, $case));
}

/** @return list<string> */
function dpsFlags(string $case): array
{
    return json_decode((string) DB::scalar('SELECT to_json(flags) FROM cases.cases WHERE id = ?', [$case]), true);
}

/** Move a case to a state, as the state machine would. */
function dpsMove(string $case, string $state): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = now(), closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $state === 'closed' ? 'resolved' : null, $state === 'closed' ? now() : null, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function dpsState(string $sql, array $bindings = [], ?string $role = null): string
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
    $this->granter = $this->staff('Granter Dps');
    $this->approver = $this->staff('Approver Dps');
    $this->a = $this->case('HR-2026-DPS01', DPS_OFFICE);
    $this->b = $this->case('HR-2026-DPS02', DPS_OFFICE);
    $this->triage = dpsStaff('Triage Dps', 'triage_officer');
    $this->supervisor = dpsStaff('Supervisor Dps', 'supervisor');
});

it('marks a case as a suspected duplicate, flags it, lists it from both sides and audits it on that case only', function () {
    $id = dpsMark($this->triage, $this->a, $this->b, "  Same filer text, same kebele, same day.\n");

    expect(DB::selectOne('SELECT case_id, original_case_id, reason, marked_by, marked_role, cleared_at FROM cases.duplicate_suspicions WHERE id = ?', [$id]))
        ->toEqual((object) ['case_id' => $this->a, 'original_case_id' => $this->b, 'reason' => 'Same filer text, same kebele, same day.',
            'marked_by' => $this->triage->id, 'marked_role' => 'triage_officer', 'cleared_at' => null])
        ->and(dpsFlags($this->a))->toBe(['duplicate_suspected'])
        ->and(dpsFlags($this->b))->toBe([])
        ->and(DB::select("SELECT actor_kind, actor_ref, actor_role, case_id, subject, data, host(source_ip) AS ip FROM audit.events WHERE action LIKE 'case.duplicate%' ORDER BY id"))
        ->toEqual([(object) ['actor_kind' => 'staff', 'actor_ref' => $this->triage->id, 'actor_role' => 'triage_officer', 'case_id' => $this->a,
            'subject' => 'cases.duplicate_suspicions:'.$id, 'data' => '{}', 'ip' => '192.0.2.91']]);

    $fromA = dpsList($this->supervisor, $this->a);
    expect($fromA)->toHaveCount(1)
        ->and($fromA[0])->toMatchArray([
            'id' => $id, 'this_case_is' => 'duplicate', 'case_id' => $this->b, 'reference' => 'HR-2026-DPS02', 'state' => 'registered',
            'reason' => 'Same filer text, same kebele, same day.', 'marked_by' => $this->triage->id, 'marked_by_name' => 'Triage Dps', 'marked_role' => 'triage_officer',
        ])
        ->and(array_keys($fromA[0]))->toBe(['id', 'this_case_is', 'case_id', 'reference', 'state', 'reason', 'marked_by', 'marked_by_name', 'marked_role', 'marked_at'])
        ->and(dpsList($this->supervisor, $this->b)[0])->toMatchArray(['id' => $id, 'this_case_is' => 'original', 'case_id' => $this->a, 'reference' => 'HR-2026-DPS01']);
});

it('lets a supervisor clear it with a reason, and drops the flag once no open suspicion is left', function () {
    $c = $this->case('HR-2026-DPS03', DPS_OFFICE);
    $first = dpsMark($this->triage, $this->a, $this->b);
    $second = dpsMark($this->triage, $this->a, $c);
    $onB = dpsMark($this->triage, $this->b, $c);

    dpsClear($this->supervisor, $first, " Different water points.\n");
    expect(dpsFlags($this->a))->toBe(['duplicate_suspected'])
        ->and(DB::selectOne('SELECT cleared_by, cleared_role, clear_reason FROM cases.duplicate_suspicions WHERE id = ?', [$first]))
        ->toEqual((object) ['cleared_by' => $this->supervisor->id, 'cleared_role' => 'supervisor', 'clear_reason' => 'Different water points.'])
        ->and(DB::select("SELECT actor_role, case_id, subject FROM audit.events WHERE action = 'case.duplicate_cleared'"))
        ->toEqual([(object) ['actor_role' => 'supervisor', 'case_id' => $this->a, 'subject' => 'cases.duplicate_suspicions:'.$first]]);

    dpsClear($this->supervisor, $second);
    expect(dpsFlags($this->a))->toBe([])
        ->and(dpsFlags($this->b))->toBe(['duplicate_suspected'])
        ->and(array_column(dpsList($this->supervisor, $this->a), 'id'))->toBe([])
        ->and(array_column(dpsList($this->supervisor, $c), 'id'))->toBe([$onB]);

    // Cleared, the pair may be marked again, either way round; the flag is never doubled.
    dpsMark($this->triage, $this->b, $this->a);
    dpsMark($this->triage, $this->a, $this->case('HR-2026-DPS04', DPS_OFFICE));
    expect(dpsFlags($this->b))->toBe(['duplicate_suspected'])
        ->and(dpsFlags($this->a))->toBe(['duplicate_suspected']);
});

it('drops the flag of a case that is still the original of another suspicion', function () {
    $c = $this->case('HR-2026-DPS0A', DPS_OFFICE);
    $id = dpsMark($this->triage, $this->a, $this->b);
    dpsMark($this->triage, $c, $this->a);

    dpsClear($this->supervisor, $id);
    expect(dpsFlags($this->a))->toBe([])
        ->and(dpsFlags($c))->toBe(['duplicate_suspected']);
});

it('keeps other flags of the case', function () {
    DB::update("UPDATE cases.cases SET flags = '{retaliation_reported}' WHERE id = ?", [$this->a]);
    $id = dpsMark($this->triage, $this->a, $this->b);
    expect(dpsFlags($this->a))->toBe(['retaliation_reported', 'duplicate_suspected']);

    dpsClear($this->supervisor, $id);
    expect(dpsFlags($this->a))->toBe(['retaliation_reported']);
});

it('lets triage, the officer and their seniors mark, and only a supervisor or above clear', function () {
    $translator = dpsStaff('Translator Dps', 'translator');
    expect(fn () => dpsMark($translator, $this->a, $this->b))->toThrow(TransitionRefused::class)
        ->and(dpsFlags($this->a))->toBe([]);

    $ids = [];
    foreach (['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head'] as $n => $role) {
        $id = dpsMark(dpsStaff("Marker {$role}", $role), $this->a, $this->case('HR-2026-DPS1'.$n, DPS_OFFICE));
        expect(DB::scalar('SELECT marked_role FROM cases.duplicate_suspicions WHERE id = ?', [$id]))->toBe($role);
        $ids[] = $id;
    }

    foreach ([$this->triage, dpsStaff('Officer Dps', 'case_officer'), $translator] as $person) {
        expect(fn () => dpsClear($person, $ids[0]))->toThrow(TransitionRefused::class);
    }
    expect(DB::scalar('SELECT count(*) FROM cases.duplicate_suspicions WHERE cleared_at IS NOT NULL'))->toBe(0);

    foreach (['supervisor', 'office_head', 'grievance_office_head'] as $n => $role) {
        dpsClear(dpsStaff("Clearer {$role}", $role), $ids[$n]);
        expect(DB::scalar('SELECT cleared_role FROM cases.duplicate_suspicions WHERE id = ?', [$ids[$n]]))->toBe($role);
    }
});

it('records the most specific role of a person who holds two', function () {
    $both = dpsStaff('Triage And Officer Dps', 'triage_officer');
    $senior = dpsStaff('Supervisor And Head Dps', 'office_head');
    foreach ([[$both, 'case_officer'], [$senior, 'supervisor']] as [$person, $role]) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'region', NULL, ?, ?)",
            [$person->id, $role, test()->granter, test()->approver],
        );
    }

    $id = dpsMark($both, $this->a, $this->b);
    dpsClear($senior, $id);
    expect(DB::selectOne('SELECT marked_role, cleared_role FROM cases.duplicate_suspicions WHERE id = ?', [$id]))
        ->toEqual((object) ['marked_role' => 'triage_officer', 'cleared_role' => 'supervisor']);
});

it('works only when the person sees both cases, and never on a tombstoned one', function () {
    $hidden = $this->case('HR-2026-DPS05', DPS_OTHER_OFFICE);
    $local = dpsStaff('Officer Local Dps', 'case_officer', DPS_OFFICE);
    $excluded = dpsStaff('Triage Excluded Dps', 'triage_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->b, $excluded->id]);

    expect(fn () => dpsMark($local, $this->a, $hidden))->toThrow(CaseNotFound::class)
        ->and(fn () => dpsMark($local, $hidden, $this->a))->toThrow(CaseNotFound::class)
        ->and(fn () => dpsMark($excluded, $this->a, $this->b))->toThrow(CaseNotFound::class)
        ->and(fn () => dpsMark($this->triage, $this->a, '00000000-0000-7000-8000-000000000000'))->toThrow(CaseNotFound::class)
        ->and(fn () => dpsMark($this->triage, '00000000-0000-7000-8000-000000000000', $this->a))->toThrow(CaseNotFound::class);

    // A suspicion naming a case hidden from the person: not listed, not cleared.
    $id = dpsMark($this->triage, $this->a, $hidden);
    $localSupervisor = dpsStaff('Supervisor Local Dps', 'supervisor', DPS_OFFICE);
    expect(dpsList($localSupervisor, $this->a))->toBe([])
        ->and(dpsFlags($this->a))->toBe(['duplicate_suspected'])
        ->and(fn () => dpsClear($localSupervisor, $id))->toThrow(CaseNotFound::class)
        ->and(fn () => dpsClear($this->supervisor, '00000000-0000-7000-8000-000000000000'))->toThrow(CaseNotFound::class)
        ->and(fn () => dpsClear($localSupervisor, dpsMark($this->triage, $hidden, $this->b)))->toThrow(CaseNotFound::class)
        ->and(fn () => dpsList($local, $hidden))->toThrow(CaseNotFound::class);

    foreach ([$this->b, $hidden] as $gone) {
        dpsMove($gone, 'closed');
        DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
            woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$gone]);
    }
    expect(fn () => dpsMark($this->triage, $this->a, $this->b))->toThrow(CaseNotFound::class)
        ->and(fn () => dpsClear($this->supervisor, $id))->toThrow(CaseNotFound::class);

    $c = $this->case('HR-2026-DPS06', DPS_OFFICE);
    dpsMove($c, 'closed');
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$c]);
    expect(fn () => dpsMark($this->triage, $c, $this->a))->toThrow(CaseNotFound::class);
});

it('marks only an open case, as a duplicate of a case in any state', function () {
    foreach (['resolved', 'closed'] as $n => $state) {
        $done = $this->case('HR-2026-DPS2'.$n, DPS_OFFICE);
        dpsMove($done, $state);
        expect(fn () => dpsMark($this->triage, $done, $this->a))->toThrow(TransitionNotAllowed::class);
        dpsMark($this->triage, $this->case('HR-2026-DPS3'.$n, DPS_OFFICE), $done);
    }

    foreach (['triage', 'assigned', 'investigation', 'on_hold', 'appeal'] as $n => $state) {
        $open = $this->case('HR-2026-DPS4'.$n, DPS_OFFICE);
        dpsMove($open, $state);
        dpsMark($this->triage, $open, $this->a);
    }

    // A suspicion is still cleared after its case is closed.
    $id = dpsMark($this->triage, $this->b, $this->case('HR-2026-DPS50', DPS_OFFICE));
    dpsMove($this->b, 'closed');
    dpsClear($this->supervisor, $id);
    expect(dpsFlags($this->b))->toBe([])
        ->and(DB::scalar('SELECT count(*) FROM cases.duplicate_suspicions'))->toBe(8);
});

it('refuses a case as its own duplicate, a pair already suspected either way round, and clearing twice', function () {
    expect(fn () => dpsMark($this->triage, $this->a, $this->a))->toThrow(InvalidArgumentException::class);

    $id = dpsMark($this->triage, $this->a, $this->b);
    expect(fn () => dpsMark($this->triage, $this->a, $this->b))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => dpsMark($this->triage, $this->b, $this->a))->toThrow(TransitionNotAllowed::class)
        ->and(dpsFlags($this->b))->toBe([]);

    dpsClear($this->supervisor, $id);
    expect(fn () => dpsClear($this->supervisor, $id))->toThrow(TransitionNotAllowed::class)
        // Already cleared is refused as such, even with a blank reason.
        ->and(fn () => dpsClear($this->supervisor, $id, '  '))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'case.duplicate_cleared'"))->toBe(1);
});

it('needs a reason of 1 to 1000 characters', function (string $reason) {
    expect(fn () => dpsMark($this->triage, $this->a, $this->b, $reason))->toThrow(InvalidArgumentException::class)
        ->and(dpsFlags($this->a))->toBe([]);

    $id = dpsMark($this->triage, $this->a, $this->b);
    expect(fn () => dpsClear($this->supervisor, $id, $reason))->toThrow(InvalidArgumentException::class)
        ->and(dpsFlags($this->a))->toBe(['duplicate_suspected']);
})->with([
    'blank' => [" \t\r\n"],
    'too long' => [str_repeat('a', 1001)],
]);

it('takes a reason of exactly 1 or 1000 characters', function () {
    $id = dpsMark($this->triage, $this->a, $this->b, ' x ');
    dpsClear($this->supervisor, $id, str_repeat('ሀ', 1000));

    expect(DB::selectOne('SELECT reason, char_length(clear_reason) AS n FROM cases.duplicate_suspicions'))->toEqual((object) ['reason' => 'x', 'n' => 1000]);
});

it('lists open suspicions oldest first', function () {
    $c = $this->case('HR-2026-DPS07', DPS_OFFICE);
    $d = $this->case('HR-2026-DPS08', DPS_OFFICE);
    $first = dpsMark($this->triage, $this->a, $this->b);
    $second = dpsMark($this->triage, $c, $this->a);
    $cleared = dpsMark($this->triage, $this->a, $d);
    dpsClear($this->supervisor, $cleared);
    dpsMark($this->triage, $c, $d);
    // All three pairs of a, b and c: two of them always share an end.
    $third = dpsMark($this->triage, $this->b, $c);

    expect(array_column(dpsList($this->supervisor, $this->a), 'id'))->toBe([$first, $second])
        ->and(array_column(dpsList($this->supervisor, $this->a), 'this_case_is'))->toBe(['duplicate', 'original'])
        ->and(array_column(dpsList($this->supervisor, $this->b), 'id'))->toBe([$first, $third])
        ->and(array_column(dpsList($this->supervisor, $this->b), 'case_id'))->toBe([$this->a, $c]);
});

it('never deletes a suspicion or changes it, except to clear it once', function () {
    $id = dpsMark($this->triage, $this->a, $this->b);
    $c = $this->case('HR-2026-DPS09', DPS_OFFICE);

    expect(dpsState('DELETE FROM cases.duplicate_suspicions WHERE id = ?', [$id]))->toBe('55000')
        ->and(dpsState('UPDATE cases.duplicate_suspicions SET id = gen_random_uuid() WHERE id = ?', [$id]))->toBe('55000')
        ->and(dpsState('UPDATE cases.duplicate_suspicions SET case_id = ? WHERE id = ?', [$c, $id]))->toBe('55000')
        ->and(dpsState('UPDATE cases.duplicate_suspicions SET original_case_id = ? WHERE id = ?', [$c, $id]))->toBe('55000')
        ->and(dpsState("UPDATE cases.duplicate_suspicions SET reason = 'Another reason.' WHERE id = ?", [$id]))->toBe('55000')
        ->and(dpsState('UPDATE cases.duplicate_suspicions SET marked_by = ? WHERE id = ?', [$this->supervisor->id, $id]))->toBe('55000')
        ->and(dpsState("UPDATE cases.duplicate_suspicions SET marked_role = 'supervisor' WHERE id = ?", [$id]))->toBe('55000')
        ->and(dpsState('UPDATE cases.duplicate_suspicions SET marked_at = now() WHERE id = ?', [$id]))->toBe('55000');

    dpsClear($this->supervisor, $id);
    expect(dpsState("UPDATE cases.duplicate_suspicions SET clear_reason = 'Changed.' WHERE id = ?", [$id]))->toBe('55000');
});

it('keeps each row whole in the table itself', function () {
    $insert = 'INSERT INTO cases.duplicate_suspicions (case_id, original_case_id, reason, marked_by, marked_role, cleared_by, cleared_role, cleared_at, clear_reason)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)';
    $t = $this->triage->id;
    $s = $this->supervisor->id;
    $later = now()->addMinute()->toIso8601String();
    $earlier = now()->subDay()->toIso8601String();
    $row = fn (array $over = []): array => array_values(array_replace(
        ['case' => $this->a, 'original' => $this->b, 'reason' => 'Same text.', 'by' => $t, 'role' => 'triage_officer',
            'cleared_by' => $s, 'cleared_role' => 'supervisor', 'cleared_at' => $later, 'clear_reason' => 'Not the same.'],
        $over,
    ));

    expect(dpsState($insert, $row(['original' => $this->a])))->toBe('23514')
        ->and(dpsState($insert, $row(['reason' => ' '])))->toBe('23514')
        ->and(dpsState($insert, $row(['reason' => str_repeat('a', 1001)])))->toBe('23514')
        ->and(dpsState($insert, $row(['clear_reason' => ' '])))->toBe('23514')
        ->and(dpsState($insert, $row(['clear_reason' => str_repeat('a', 1001)])))->toBe('23514')
        ->and(dpsState($insert, $row(['cleared_by' => null])))->toBe('23514')
        ->and(dpsState($insert, $row(['cleared_role' => null])))->toBe('23514')
        ->and(dpsState($insert, $row(['cleared_at' => null])))->toBe('23514')
        ->and(dpsState($insert, $row(['clear_reason' => null])))->toBe('23514')
        ->and(dpsState($insert, $row(['cleared_at' => $earlier])))->toBe('23514')
        ->and(dpsState($insert, $row()))->toBe('')
        ->and(dpsState($insert, $row(['cleared_by' => null, 'cleared_role' => null, 'cleared_at' => null, 'clear_reason' => null])))->toBe('')
        ->and(dpsState($insert, $row(['cleared_by' => null, 'cleared_role' => null, 'cleared_at' => null, 'clear_reason' => null])))->toBe('');

    // One open suspicion per pair, whichever way round, even past the functions.
    dpsMark($this->triage, $this->a, $this->b);
    $open = ['cleared_by' => null, 'cleared_role' => null, 'cleared_at' => null, 'clear_reason' => null];
    expect(dpsState($insert, $row($open)))->toBe('23505')
        ->and(dpsState($insert, $row(['case' => $this->b, 'original' => $this->a] + $open)))->toBe('23505')
        ->and(dpsState($insert, $row(['case' => $this->b, 'original' => $this->a])))->toBe('');
});

it('shows suspicions only to staff who see both cases, and to no other role', function () {
    dpsMark($this->triage, $this->a, $this->b);
    $elsewhere = dpsStaff('Officer Elsewhere Dps', 'case_officer', DPS_OTHER_OFFICE);
    $count = fn (StaffUser $user): int => test()->asRole('gms_staff', $user->id, fn () => (int) DB::scalar('SELECT count(*) FROM cases.duplicate_suspicions'));

    $hidden = $this->case('HR-2026-DPS0B', DPS_OTHER_OFFICE);
    $local = dpsStaff('Supervisor Local Dps', 'supervisor', DPS_OFFICE);
    dpsMark($this->triage, $hidden, $this->a);
    dpsMark($this->triage, $this->b, $hidden);

    expect($count($this->supervisor))->toBe(3)
        ->and($count($local))->toBe(1)
        ->and($count($elsewhere))->toBe(0)
        ->and(DB::scalar("SELECT has_function_privilege('gms_staff', 'cases.mark_duplicate_suspected(uuid, uuid, text, inet)', 'EXECUTE')"))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('gms_staff', 'cases.clear_duplicate_suspicion(uuid, text, inet)', 'EXECUTE')"))->toBeTrue();

    foreach (['gms_citizen', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
        expect(dpsState('SELECT * FROM cases.duplicate_suspicions', role: $role))->toBe('42501')
            ->and(dpsState('SELECT cases.mark_duplicate_suspected(?::uuid, ?::uuid, ?, NULL)', [$this->a, $this->b, 'Same text.'], $role))->toBe('42501')
            ->and(dpsState('SELECT cases.clear_duplicate_suspicion(?::uuid, ?, NULL)', [$this->a, 'Not the same.'], $role))->toBe('42501');
    }

    expect(dpsState("INSERT INTO cases.duplicate_suspicions (case_id, original_case_id, reason, marked_by, marked_role) VALUES (?, ?, 'Same text.', ?, 'triage_officer')",
        [$this->b, $this->a, $this->triage->id], 'gms_staff'))->toBe('42501')
        ->and(dpsState("UPDATE cases.cases SET flags = '{}'", role: 'gms_staff'))->toBe('42501')
        ->and(DB::scalar("SELECT relforcerowsecurity FROM pg_class WHERE oid = 'cases.duplicate_suspicions'::regclass"))->toBeTrue()
        ->and(array_map(fn (object $r): string => $r->grantee.':'.$r->privilege_type, DB::select(
            "SELECT grantee, privilege_type FROM information_schema.role_table_grants
             WHERE table_schema = 'cases' AND table_name = 'duplicate_suspicions' AND grantee <> 'gms_owner' ORDER BY grantee, privilege_type"
        )))->toBe(['gms_staff:SELECT']);
});
