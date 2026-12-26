<?php

use App\Actions\Cases\ListQueueDeadlines;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The deadline column of the queues (screen C03; issue #1207), over
| sla.queue_deadlines, read as gms_staff so RLS and the exclusion set
| apply. Synthetic staff and cases only.
*/

const QDL_OFFICE_A = '00000000-0000-7000-8000-0000001207a1';
const QDL_OFFICE_B = '00000000-0000-7000-8000-0000001207b1';

/** A case officer in QDL_OFFICE_A. */
function qdlStaff(string $name): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?)",
        [$id, QDL_OFFICE_A, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, QDL_OFFICE_A]);

    return StaffUser::query()->findOrFail($id);
}

/** A case registered $daysAgo days ago (its clocks start then), in $state since the day after, in $office. */
function qdlCase(string $reference, string $state, int $daysAgo, string $office = QDL_OFFICE_A): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, lead_office_id, created_at, state_changed_at)
         VALUES (?, ?, now() - make_interval(days => ?), now() - make_interval(days => ?)) RETURNING id',
        [$reference, $office, $daysAgo, $daysAgo],
    );
    DB::update(
        "UPDATE cases.cases SET state = ?, state_changed_at = now() - make_interval(days => ?),
            closure_reason = CASE WHEN ? = 'closed' THEN 'withdrawn' END, closed_at = CASE WHEN ? = 'closed' THEN now() END
         WHERE id = ?",
        [$state, $daysAgo - 1, $state, $state, $id],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/**
 * The soonest due time of the case's running staff clocks, read by the
 * test superuser.
 */
function qdlSoonest(string $caseId): string
{
    return (string) DB::scalar(
        "SELECT min(sla.clock_due_at(k, now()))::text FROM sla.case_clocks k
         WHERE k.case_id = ? AND k.stopped_at IS NULL AND k.kind IN ('first_response', 'resolution', 'appeal')",
        [$caseId],
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Qdl');
    $this->approver = $this->staff('Approver Qdl');
    DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, 'QDL-A', 'Synthetic Office Qdl A'), (?, 'QDL-B', 'Synthetic Office Qdl B')", [QDL_OFFICE_A, QDL_OFFICE_B]);
    $this->officer = qdlStaff('Officer Qdl');

    $this->cases = [
        'on_track' => qdlCase('GMS-2019-120701', 'investigation', 3),
        'at_risk' => qdlCase('GMS-2019-120702', 'investigation', 18),
        'breached' => qdlCase('GMS-2019-120703', 'investigation', 25),
        // the first response long breached, the resolution clock at risk
        'two_clocks' => qdlCase('GMS-2019-120704', 'assigned', 20),
        'on_hold' => qdlCase('GMS-2019-120705', 'on_hold', 18),
        'closed' => qdlCase('GMS-2019-120706', 'closed', 40),
        'other_office' => qdlCase('GMS-2019-120707', 'investigation', 18, QDL_OFFICE_B),
        'tombstoned' => qdlCase('GMS-2019-120708', 'investigation', 18),
    ];
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->cases['tombstoned']]);
});

it('gives the soonest due time, whether a clock is paused and the worst health of each case the person sees', function () {
    $deadlines = $this->asRole('gms_staff', null, fn (): array => app(ListQueueDeadlines::class)->handle($this->officer, array_values($this->cases)));
    $byCase = [];
    foreach ($this->cases as $name => $id) {
        if (isset($deadlines[$id])) {
            $byCase[$name] = $deadlines[$id]['health'].($deadlines[$id]['paused'] ? ', paused' : '');
        }
    }

    expect($byCase)->toBe([
        'on_track' => 'on_track',
        'at_risk' => 'at_risk',
        'breached' => 'breached',
        'two_clocks' => 'breached',
        'on_hold' => 'on_track, paused',
    ]);

    foreach (['on_track', 'at_risk', 'breached', 'two_clocks', 'on_hold'] as $name) {
        expect(DB::scalar('SELECT ?::timestamptz = ?::timestamptz', [$deadlines[$this->cases[$name]]['due_at'], qdlSoonest($this->cases[$name])]))->toBeTrue($name);
    }
});

it('leaves out what the person may not see, a malformed id, and a case with no running staff clock', function () {
    $deadlines = $this->asRole('gms_staff', null, fn (): array => app(ListQueueDeadlines::class)->handle(
        $this->officer,
        [$this->cases['other_office'], $this->cases['tombstoned'], $this->cases['closed'], 'not-a-case', $this->cases['on_track']],
    ));

    expect(array_keys($deadlines))->toBe([$this->cases['on_track']])
        ->and($this->asRole('gms_staff', null, fn (): array => app(ListQueueDeadlines::class)->handle($this->officer, [])))->toBe([]);
});

it('takes at most 500 cases a call, and is for staff only', function () {
    $many = '{'.implode(',', array_map(fn (int $n): string => sprintf('00000000-0000-7000-8000-%012d', $n), range(1, 501))).'}';
    $call = fn () => $this->asRole('gms_staff', $this->officer->id, fn () => DB::select('SELECT * FROM sla.queue_deadlines(?::uuid[])', [$many]));

    expect($call)->toThrow(QueryException::class, '22023')
        ->and(ListQueueDeadlines::MAX)->toBe(500)
        ->and(DB::scalar("SELECT has_function_privilege('gms_staff', 'sla.queue_deadlines(uuid[])', 'EXECUTE')"))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('gms_worker', 'sla.queue_deadlines(uuid[])', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'sla.queue_deadlines(uuid[])', 'EXECUTE')"))->toBeFalse();
});
