<?php

use App\Actions\Cases\ListQueue;
use App\Domain\Cases\CaseQueue;
use App\Domain\Cases\QueueNotAllowed;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| The staff queue tabs (issue #166; staff-console-map.md §4), read as
| gms_staff so RLS and the exclusion set apply. Synthetic cases only.
*/

const SQ_OFFICE_A = '00000000-0000-7000-8000-0000000007a1';
const SQ_OFFICE_B = '00000000-0000-7000-8000-0000000007b1';

/** A staff member with one role, scoped to one office, to the region (null), or to the independent queue. */
function sqStaff(string $name, string $role, ?string $office = null, bool $independent = false): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $independent ? 'independent_queue' : ($office === null ? 'region' : 'office'), $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** A case in $state, its state entered $minutesAgo ago. */
function sqCase(string $reference, string $state, ?string $office = SQ_OFFICE_A, int $minutesAgo = 60, string $sensitivity = 'normal'): string
{
    $id = test()->case($reference, $office, $sensitivity);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = ?, state_changed_at = clock_timestamp() - make_interval(mins => ?),
            closure_reason = CASE WHEN ? = 'closed' THEN 'withdrawn' END, closed_at = CASE WHEN ? = 'closed' THEN clock_timestamp() END
         WHERE id = ?",
        [$state, $minutesAgo, $state, $state, $id],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** The open assignment of the case: accepted by $officer, or not yet. */
function sqAssign(string $caseId, ?StaffUser $officer, string $office = SQ_OFFICE_A): void
{
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$caseId]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, CASE WHEN ? THEN clock_timestamp() END)',
        [$caseId, $office, $officer?->id, $officer !== null],
    );
}

/** An open hold with this review date. */
function sqHold(string $caseId, StaffUser $by, string $reviewOn): void
{
    $message = (string) DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'supervisor', 'Synthetic: a court is hearing the same matter.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [$by->id, $caseId],
    );
    DB::insert(
        "INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by) VALUES (?, 'court_case', ?, ?::date, ?)",
        [$caseId, $message, $reviewOn, $by->id],
    );
}

/** An interim reply waiting for approval, sent by $by. */
function sqInterimReply(string $caseId, StaffUser $by): string
{
    return (string) DB::scalar(
        "INSERT INTO sla.interim_replies (case_id, clock_id, reason_code, explanation, explanation_language, new_due_date, sent_by)
         SELECT ?, k.id, 'complex_matter', 'Synthetic: the matter needs a field visit.', 'en', sla.local_day(k.due_at) + 5, ?
         FROM sla.case_clocks k WHERE k.case_id = ? AND k.kind = 'resolution' AND k.stopped_at IS NULL RETURNING id",
        [$caseId, $by->id, $caseId],
    );
}

/**
 * The references in the queue, as $user sees it under RLS.
 *
 * @return list<string>
 */
function sqQueue(StaffUser $user, CaseQueue $queue, ?string $today = null): array
{
    $rows = test()->asRole('gms_staff', null, fn () => (new ListQueue)->handle(
        $user, $queue, $today === null ? null : CarbonImmutable::parse($today),
    ));

    return array_column($rows, 'reference');
}

function sqToday(int $days = 0): string
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->addDays($days)->toDateString();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sq');
    $this->approver = $this->staff('Approver Sq');
    $this->triage = sqStaff('Triage Sq', 'triage_officer');
    $this->officerA = sqStaff('Officer A Sq', 'case_officer', SQ_OFFICE_A);
    $this->officerA2 = sqStaff('Officer A2 Sq', 'case_officer', SQ_OFFICE_A);
    $this->officerB = sqStaff('Officer B Sq', 'case_officer', SQ_OFFICE_B);
    $this->supervisorA = sqStaff('Supervisor A Sq', 'supervisor', SQ_OFFICE_A);
    $this->headA = sqStaff('Office Head A Sq', 'office_head', SQ_OFFICE_A);
});

it('lists new and triage cases for triage officers, longest-waiting first', function () {
    sqCase('GMS-2019-000701', 'triage', null, 30);
    sqCase('GMS-2019-000702', 'registered', null, 90);
    sqCase('GMS-2019-000703', 'assigned');

    $rows = $this->asRole('gms_staff', null, fn () => (new ListQueue)->handle($this->triage, CaseQueue::Triage));

    expect(array_column($rows, 'reference'))->toBe(['GMS-2019-000702', 'GMS-2019-000701'])
        ->and(array_keys($rows[0]))->toBe(['id', 'reference', 'state', 'lead_office_id', 'escalation_level', 'since'])
        ->and($rows[0])->toMatchArray(['state' => 'registered', 'lead_office_id' => null, 'escalation_level' => 0]);
});

it('lists my open cases, and only mine', function () {
    $mine = sqCase('GMS-2019-000711', 'investigation');
    sqAssign($mine, $this->officerA);
    $other = sqCase('GMS-2019-000712', 'investigation');
    sqAssign($other, $this->officerA2);
    $closed = sqCase('GMS-2019-000713', 'closed');
    sqAssign($closed, $this->officerA);
    $moved = sqCase('GMS-2019-000714', 'assigned');
    sqAssign($moved, $this->officerA);
    sqAssign($moved, null, SQ_OFFICE_B);

    expect(sqQueue($this->officerA, CaseQueue::MyCases))->toBe(['GMS-2019-000711'])
        ->and(sqQueue($this->officerA2, CaseQueue::MyCases))->toBe(['GMS-2019-000712']);
});

it('lists cases given to my office that nobody accepted, never outside my scope or where I am excluded', function () {
    $open = sqCase('GMS-2019-000721', 'assigned'); // entering assigned opens an unaccepted assignment (#164)
    $accepted = sqCase('GMS-2019-000722', 'assigned');
    sqAssign($accepted, $this->officerA2);
    sqCase('GMS-2019-000724', 'assigned', SQ_OFFICE_B);
    $investigating = sqCase('GMS-2019-000725', 'investigation');
    sqAssign($investigating, null);

    expect(sqQueue($this->officerA, CaseQueue::NotAccepted))->toBe(['GMS-2019-000721'])
        ->and(sqQueue($this->supervisorA, CaseQueue::NotAccepted))->toBe(['GMS-2019-000721'])
        ->and(sqQueue($this->officerB, CaseQueue::NotAccepted))->toBe(['GMS-2019-000724']);

    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$open, $this->officerA->id]);
    expect(sqQueue($this->officerA, CaseQueue::NotAccepted))->toBe([]);
});

it('lists cases waiting on the citizen in my scope', function () {
    sqCase('GMS-2019-000731', 'awaiting_citizen');
    sqCase('GMS-2019-000732', 'awaiting_citizen', SQ_OFFICE_B);
    sqCase('GMS-2019-000733', 'investigation');

    expect(sqQueue($this->officerA, CaseQueue::AwaitingCitizen))->toBe(['GMS-2019-000731'])
        ->and(sqQueue($this->officerB, CaseQueue::AwaitingCitizen))->toBe(['GMS-2019-000732']);
});

it('lists holds whose review date has come', function () {
    sqHold(sqCase('GMS-2019-000741', 'on_hold'), $this->supervisorA, sqToday());
    sqHold(sqCase('GMS-2019-000742', 'on_hold', minutesAgo: 120), $this->supervisorA, sqToday(1));
    $ended = sqCase('GMS-2019-000743', 'on_hold');
    sqHold($ended, $this->supervisorA, sqToday());
    DB::update("UPDATE cases.holds SET ended_at = clock_timestamp(), outcome = 'resumed' WHERE case_id = ?", [$ended]);

    expect(sqQueue($this->supervisorA, CaseQueue::OnHoldReviewDue))->toBe(['GMS-2019-000741'])
        ->and(sqQueue($this->officerA, CaseQueue::OnHoldReviewDue, sqToday(1)))->toBe(['GMS-2019-000742', 'GMS-2019-000741']);
});

it('lists proposals and interim replies waiting for my decision, never my own', function () {
    $proposed = sqCase('GMS-2019-000751', 'pending_approval', minutesAgo: 90);
    DB::insert("INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, proposed_at) VALUES (?, 'remedied', ?, clock_timestamp())", [$proposed, $this->officerA->id]);
    $byMe = sqCase('GMS-2019-000752', 'pending_approval', minutesAgo: 80);
    DB::insert("INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, proposed_at) VALUES (?, 'remedied', ?, clock_timestamp())", [$byMe, $this->supervisorA->id]);
    sqInterimReply(sqCase('GMS-2019-000753', 'investigation', minutesAgo: 70), $this->officerA);
    sqInterimReply(sqCase('GMS-2019-000754', 'investigation', minutesAgo: 60), $this->supervisorA);
    $approved = sqCase('GMS-2019-000755', 'investigation', minutesAgo: 50);
    $reply = sqInterimReply($approved, $this->officerA);
    DB::insert(
        "INSERT INTO sla.extensions (clock_id, interim_reply_id, seq, days, approved_by, approver_level) SELECT clock_id, id, 1, 5, ?, 'supervisor' FROM sla.interim_replies WHERE id = ?",
        [$this->supervisorA->id, $reply],
    );
    $stopped = sqCase('GMS-2019-000756', 'investigation', minutesAgo: 40);
    sqInterimReply($stopped, $this->officerA);
    DB::update("UPDATE sla.case_clocks SET stopped_at = clock_timestamp(), met_original = true WHERE case_id = ? AND kind = 'resolution'", [$stopped]);
    $decided = sqCase('GMS-2019-000757', 'pending_approval', minutesAgo: 30);
    DB::insert("INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, proposed_at, decision, decided_by, decided_at) VALUES (?, 'remedied', ?, clock_timestamp(), 'returned', ?, clock_timestamp())", [$decided, $this->officerA->id, $this->headA->id]);

    expect(sqQueue($this->supervisorA, CaseQueue::Approvals))->toBe(['GMS-2019-000751', 'GMS-2019-000753'])
        ->and(sqQueue($this->headA, CaseQueue::Approvals))->toBe(['GMS-2019-000751', 'GMS-2019-000752', 'GMS-2019-000753', 'GMS-2019-000754']);
});

it('lists appeals for appellate officers outside the lead office', function () {
    sqCase('GMS-2019-000761', 'appeal');
    sqCase('GMS-2019-000762', 'appeal', SQ_OFFICE_B);
    sqCase('GMS-2019-000763', 'resolved');
    $regional = sqStaff('Appellate Sq', 'appellate_officer');
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$regional->id, SQ_OFFICE_B]);

    expect(sqQueue($regional, CaseQueue::Appeals))->toBe(['GMS-2019-000761']);
});

it('lists open senior-official cases for the independent queue only', function () {
    $handler = sqStaff('Queue Handler Sq', 'independent_queue_handler', independent: true);
    sqCase('GMS-2019-000771', 'assigned', sensitivity: 'senior_official');
    sqCase('GMS-2019-000772', 'closed', sensitivity: 'senior_official');
    sqCase('GMS-2019-000773', 'assigned');

    expect(sqQueue($handler, CaseQueue::IndependentQueue))->toBe(['GMS-2019-000771'])
        ->and(sqQueue($this->triage, CaseQueue::Triage))->toBe([]);
});

it('refuses a tab the person holds no role for now', function () {
    expect(fn () => sqQueue($this->officerA, CaseQueue::Triage))->toThrow(QueueNotAllowed::class)
        ->and(fn () => sqQueue($this->triage, CaseQueue::Approvals))->toThrow(QueueNotAllowed::class)
        ->and(fn () => sqQueue($this->triage, CaseQueue::Appeals))->toThrow(QueueNotAllowed::class)
        ->and(fn () => sqQueue($this->triage, CaseQueue::IndependentQueue))->toThrow(QueueNotAllowed::class)
        ->and(sqQueue($this->supervisorA, CaseQueue::AwaitingCitizen))->toBe([]);

    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->supervisorA->id]);
    expect(fn () => sqQueue($this->supervisorA, CaseQueue::AwaitingCitizen))->toThrow(QueueNotAllowed::class);
});
