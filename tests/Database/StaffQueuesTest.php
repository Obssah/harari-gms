<?php

use App\Actions\Ai\DecideSuggestion;
use App\Actions\Ai\IgnoreUnansweredSuggestions;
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
        ->and(array_keys($rows[0]))->toBe(['id', 'reference', 'state', 'lead_office_id', 'lead_office_name', 'escalation_level', 'since', 'received_at', 'category_id', 'woreda_name', 'channel', 'locale', 'is_urgent', 'senior_official', 'assisted'])
        ->and($rows[0])->toMatchArray(['state' => 'registered', 'lead_office_id' => null, 'escalation_level' => 0]);
});

it('gives each row when it was received, its category, woreda, channel, language and flags (screen C03, issue #1207)', function () {
    DB::insert("INSERT INTO directory.woredas (id, code, name, kind) VALUES ('00000000-0000-7000-8000-0000001207c1', 'W-SQ', 'Synthetic woreda Sq', 'urban')");
    $category = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('sq_water', 'Synthetic water Sq') RETURNING id");
    $flagged = sqCase('GMS-2019-000711', 'triage', null, 90);
    DB::update(
        "UPDATE cases.cases SET woreda_id = '00000000-0000-7000-8000-0000001207c1', category_id = ?, channel = 'paper', locale = 'om', is_urgent = true WHERE id = ?",
        [$category, $flagged],
    );
    $plain = sqCase('GMS-2019-000712', 'triage', null, 30);
    DB::update("UPDATE cases.cases SET channel = 'sms' WHERE id = ?", [$plain]);
    $handler = sqStaff('Queue Handler Sq', 'independent_queue_handler', independent: true);
    sqCase('GMS-2019-000713', 'assigned', sensitivity: 'senior_official');
    $received = fn (string $id): string => (string) DB::scalar('SELECT created_at::text FROM cases.cases WHERE id = ?', [$id]);

    $rows = $this->asRole('gms_staff', null, fn () => (new ListQueue)->handle($this->triage, CaseQueue::Triage));
    $senior = $this->asRole('gms_staff', null, fn () => (new ListQueue)->handle($handler, CaseQueue::IndependentQueue));

    expect(array_column($rows, 'reference'))->toBe(['GMS-2019-000711', 'GMS-2019-000712'])
        ->and($rows[0])->toMatchArray([
            'received_at' => $received($flagged), 'category_id' => $category, 'woreda_name' => 'Synthetic woreda Sq',
            'channel' => 'paper', 'locale' => 'om', 'is_urgent' => true, 'senior_official' => false, 'assisted' => true,
        ])
        ->and($rows[1])->toMatchArray([
            'category_id' => null, 'woreda_name' => null, 'channel' => 'sms', 'is_urgent' => false, 'senior_official' => false, 'assisted' => false,
        ])
        ->and($senior[0])->toMatchArray(['reference' => 'GMS-2019-000713', 'senior_official' => true]);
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
    $regional = sqStaff('Appellate Sq', 'appellate_officer');
    $other = sqStaff('Appellate Other Sq', 'appellate_officer');
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$regional->id, SQ_OFFICE_B]);
    foreach ([
        ['GMS-2019-000761', SQ_OFFICE_A, null, null],
        ['GMS-2019-000762', SQ_OFFICE_B, null, null],
        // claimed: only the officer who claimed it sees it (#174)
        ['GMS-2019-000764', SQ_OFFICE_A, $other, null],
        ['GMS-2019-000765', SQ_OFFICE_A, $regional, null],
        // decided: the case left the appeal state
        ['GMS-2019-000766', SQ_OFFICE_A, null, 'closed'],
    ] as [$reference, $office, $claimedBy, $state]) {
        DB::insert(
            "INSERT INTO cases.appeals (case_id, grounds_code, appellate_officer_id) VALUES (?, 'unfair', ?)",
            [sqCase($reference, $state ?? 'appeal', $office), $claimedBy?->id],
        );
    }
    sqCase('GMS-2019-000763', 'resolved');

    expect(sqQueue($regional, CaseQueue::Appeals))->toBe(['GMS-2019-000761', 'GMS-2019-000765'])
        ->and(sqQueue($other, CaseQueue::Appeals))->toBe(['GMS-2019-000761', 'GMS-2019-000762', 'GMS-2019-000764']);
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

/** A case registered $daysAgo days ago (its resolution clock starts then), in $state since $stateDaysAgo days. */
function sqAgedCase(string $reference, string $state, int $daysAgo, int $stateDaysAgo, ?string $office = SQ_OFFICE_A): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, lead_office_id, created_at, state_changed_at)
         VALUES (?, ?, now() - make_interval(days => ?), now() - make_interval(days => ?)) RETURNING id',
        [$reference, $office, $daysAgo, $daysAgo],
    );
    DB::update(
        "UPDATE cases.cases SET state = ?, state_changed_at = now() - make_interval(days => ?),
            closure_reason = CASE WHEN ? = 'closed' THEN 'withdrawn' END, closed_at = CASE WHEN ? = 'closed' THEN now() - make_interval(days => ?) END
         WHERE id = ?",
        [$state, $stateDaysAgo, $state, $state, $stateDaysAgo, $id],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** An escalation step of the case, $daysAgo days ago, alerting $to at $atLevel; the case's level becomes $caseLevel. */
function sqEscalation(string $caseId, int $from, int $level, string $reason, float $daysAgo, ?StaffUser $to, int $atLevel, int $caseLevel): void
{
    $trigger = match ($reason) {
        'left_breach' => 'reset',
        'breach_without_reply' => 'breach',
        default => 'threshold',
    };
    $event = (string) DB::scalar(
        'INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at)
         VALUES (?, ?, ?, ?, ?, now() - make_interval(secs => ?)) RETURNING id',
        [$caseId, $from, $level, $trigger, $reason, (int) round($daysAgo * 86400)],
    );
    if ($to !== null) {
        DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, ?)', [$event, $to->id, $atLevel]);
    }
    DB::update('UPDATE cases.cases SET escalation_level = ? WHERE id = ?', [$caseLevel, $caseId]);
}

it('lists cases whose staff clocks are at risk or breached, in my scope', function () {
    sqAgedCase('GMS-2019-000781', 'investigation', 18, 17);
    sqAgedCase('GMS-2019-000782', 'investigation', 3, 2);
    // past half its time, short of the at-risk share
    sqAgedCase('GMS-2019-000790', 'investigation', 13, 12);
    sqAgedCase('GMS-2019-000783', 'investigation', 25, 24);
    sqAgedCase('GMS-2019-000784', 'investigation', 18, 17, SQ_OFFICE_B);
    // the first response (3 working days) breached; the resolution clock is under half used
    sqAgedCase('GMS-2019-000785', 'assigned', 10, 9);
    // the appeal decision (30 days) breached
    sqAgedCase('GMS-2019-000786', 'appeal', 60, 35);
    // on hold since the day after registration: paused time is left out
    sqAgedCase('GMS-2019-000787', 'on_hold', 18, 17);
    // only the citizen's rating window runs, and it is over: not a staff deadline
    sqAgedCase('GMS-2019-000788', 'resolved', 40, 20);
    sqAgedCase('GMS-2019-000789', 'closed', 40, 1);

    $expected = ['GMS-2019-000786', 'GMS-2019-000783', 'GMS-2019-000781', 'GMS-2019-000785'];
    expect(sqQueue($this->officerA, CaseQueue::AtRiskOrBreached))->toBe($expected)
        ->and(sqQueue($this->supervisorA, CaseQueue::AtRiskOrBreached))->toBe($expected)
        ->and(sqQueue($this->headA, CaseQueue::AtRiskOrBreached))->toBe($expected)
        ->and(sqQueue($this->officerB, CaseQueue::AtRiskOrBreached))->toBe(['GMS-2019-000784']);
});

it('tells the health of a case only to someone who may see it', function () {
    $atRisk = sqAgedCase('GMS-2019-000791', 'investigation', 18, 17);
    $breached = sqAgedCase('GMS-2019-000792', 'investigation', 25, 24);
    $onTrack = sqAgedCase('GMS-2019-000793', 'investigation', 3, 2);
    $closed = sqAgedCase('GMS-2019-000794', 'closed', 40, 1);
    $health = fn (StaffUser $user, string $case) => $this->asRole('gms_staff', $user->id, fn () => DB::scalar('SELECT sla.case_health(?::uuid)', [$case]));

    expect($health($this->officerA, $atRisk))->toBe('at_risk')
        ->and($health($this->officerA, $breached))->toBe('breached')
        ->and($health($this->officerA, $onTrack))->toBe('on_track')
        ->and($health($this->officerA, $closed))->toBeNull()
        ->and($health($this->officerB, $breached))->toBeNull();

    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$breached, $this->officerA->id]);
    expect($health($this->officerA, $breached))->toBeNull()
        ->and(sqQueue($this->officerA, CaseQueue::AtRiskOrBreached))->toBe(['GMS-2019-000791']);
});

it('lists cases the ladder escalated to me, until the case is reset', function () {
    $goHead = sqStaff('Grievance Head Sq', 'grievance_office_head');
    $mine = sqAgedCase('GMS-2019-000801', 'investigation', 18, 17);
    sqEscalation($mine, 0, 1, 'at_risk', 2, $this->supervisorA, 1, 1);
    $climbed = sqAgedCase('GMS-2019-000802', 'investigation', 25, 24);
    sqEscalation($climbed, 0, 1, 'at_risk', 4, $this->supervisorA, 1, 1);
    sqEscalation($climbed, 1, 3, 'breach_without_reply', 3, $goHead, 3, 3);
    $reset = sqAgedCase('GMS-2019-000803', 'investigation', 18, 17);
    sqEscalation($reset, 0, 1, 'at_risk', 3, $this->supervisorA, 1, 1);
    sqEscalation($reset, 1, 0, 'left_breach', 2, null, 0, 0);
    $again = sqAgedCase('GMS-2019-000804', 'investigation', 18, 17);
    sqEscalation($again, 0, 1, 'at_risk', 3, $this->supervisorA, 1, 1);
    sqEscalation($again, 1, 0, 'left_breach', 2, null, 0, 0);
    // escalated again at the moment of the reset (one ladder step does both)
    sqEscalation($again, 0, 1, 'at_risk', 2, $this->headA, 2, 1);

    expect(sqQueue($this->supervisorA, CaseQueue::EscalatedToMe))->toBe(['GMS-2019-000802', 'GMS-2019-000801'])
        ->and(sqQueue($this->headA, CaseQueue::EscalatedToMe))->toBe(['GMS-2019-000804'])
        ->and(sqQueue($goHead, CaseQueue::EscalatedToMe))->toBe(['GMS-2019-000802']);
});

it('leaves out reminders: an L0 alert is not an escalation', function () {
    $reminded = sqAgedCase('GMS-2019-000811', 'investigation', 12, 11);
    // nobody at L0, so the half-time reminder climbed to the supervisor (rule 8)
    sqEscalation($reminded, 0, 0, 'half_time', 1, $this->supervisorA, 1, 0);
    $raised = sqAgedCase('GMS-2019-000812', 'investigation', 18, 17);
    sqEscalation($raised, 0, 0, 'half_time', 3, $this->supervisorA, 0, 0);
    sqEscalation($raised, 0, 1, 'at_risk', 2, $this->headA, 1, 1);

    expect(sqQueue($this->supervisorA, CaseQueue::EscalatedToMe))->toBe([])
        ->and(sqQueue($this->headA, CaseQueue::EscalatedToMe))->toBe(['GMS-2019-000812']);

    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$raised, $this->headA->id]);
    expect(sqQueue($this->headA, CaseQueue::EscalatedToMe))->toBe([]);
});

it('refuses the new tabs to people without their roles', function () {
    expect(fn () => sqQueue($this->triage, CaseQueue::AtRiskOrBreached))->toThrow(QueueNotAllowed::class)
        ->and(fn () => sqQueue($this->officerA, CaseQueue::EscalatedToMe))->toThrow(QueueNotAllowed::class);
});

/** An AI suggestion of $capability on the case, undecided or decided by $by. */
function sqSuggest(string $caseId, string $capability = 'spam', ?string $decision = null, ?StaffUser $by = null, int $minutesAgo = 5): void
{
    DB::insert(
        "INSERT INTO ai.suggestions (case_id, capability, locale, model, model_version, input_hash, output, created_at, decision, decided_by, decided_at)
         VALUES (?, ?, 'en', 'synthetic-model', '1', repeat('a', 64), '{\"score\": 0.9}', clock_timestamp() - make_interval(mins => ?), ?, ?,
                 CASE WHEN ?::text IS NOT NULL THEN clock_timestamp() END)",
        [$caseId, $capability, $minutesAgo, $decision, $by?->id, $decision],
    );
}

it('lists the new cases the AI flagged as spam until a triage officer rejects the flag (Q140)', function () {
    $flagged = sqCase('GMS-2019-000821', 'registered', null, 30);
    sqSuggest($flagged);
    $older = sqCase('GMS-2019-000822', 'triage', null, 90);
    sqSuggest($older, 'spam', 'accepted', $this->triage);
    $rejected = sqCase('GMS-2019-000823', 'registered', null, 70);
    sqSuggest($rejected, 'spam', 'rejected', $this->triage);
    $ignored = sqCase('GMS-2019-000824', 'registered', null, 65);
    sqSuggest($ignored, 'spam', 'ignored');
    $category = sqCase('GMS-2019-000825', 'registered', null, 60);
    sqSuggest($category, 'category');
    $assigned = sqCase('GMS-2019-000826', 'assigned', SQ_OFFICE_A, 60);
    sqSuggest($assigned);
    $closed = sqCase('GMS-2019-000827', 'closed', null, 60);
    sqSuggest($closed);
    sqCase('GMS-2019-000828', 'registered', null, 120);

    $rows = $this->asRole('gms_staff', null, fn () => (new ListQueue)->handle($this->triage, CaseQueue::SuspectedSpam));

    expect(array_column($rows, 'reference'))->toBe(['GMS-2019-000822', 'GMS-2019-000821'])
        ->and($rows[0])->toMatchArray(['state' => 'triage', 'lead_office_id' => null])
        // nothing is hidden from triage
        ->and(sqQueue($this->triage, CaseQueue::Triage))->toBe([
            'GMS-2019-000828', 'GMS-2019-000822', 'GMS-2019-000823', 'GMS-2019-000824', 'GMS-2019-000825', 'GMS-2019-000821',
        ]);
});

it('never closes or moves a case the AI flagged as spam, whatever becomes of the flag (threat model TM-1.7)', function () {
    $accepted = sqCase('GMS-2019-000831', 'registered', null, 30);
    sqSuggest($accepted);
    $unanswered = sqCase('GMS-2019-000832', 'triage', null, 30);
    sqSuggest($unanswered, 'spam', null, null, 60 * 24 * 40);
    $flag = (string) DB::scalar("SELECT id FROM ai.suggestions WHERE case_id = ? AND capability = 'spam'", [$accepted]);
    $state = fn (string $case): string => (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$case]);

    // A triage officer agrees it looks like spam; the old flag nobody answered is set aside.
    $afterAccepting = $this->asRole('gms_staff', null, function () use ($flag, $accepted, $state): array {
        app(DecideSuggestion::class)->handle($this->triage, $flag, true);

        return [(string) DB::scalar('SELECT decision FROM ai.suggestions WHERE id = ?', [$flag]), $state($accepted)];
    });
    $ignored = app(IgnoreUnansweredSuggestions::class)->handle();

    expect($afterAccepting)->toBe(['accepted', 'registered'])
        ->and($ignored)->toBe(1)
        ->and([$state($accepted), $state($unanswered)])->toBe(['registered', 'triage'])
        ->and(sqQueue($this->triage, CaseQueue::SuspectedSpam))->toBe(['GMS-2019-000831'])
        ->and(sqQueue($this->triage, CaseQueue::Triage))->toContain('GMS-2019-000831', 'GMS-2019-000832');

    // In the database: only the acceptance-rate report reads the word, and no AI function writes to a case.
    $spam = array_column(DB::select("SELECT n.nspname || '.' || p.proname AS name FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE p.prosrc ILIKE '%spam%' ORDER BY 1"), 'name');
    $writers = fn (string $schema): array => array_column(DB::select(
        "SELECT n.nspname || '.' || p.proname AS name FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
         WHERE n.nspname = ? AND p.prosrc ~* '(update|insert\\s+into|delete\\s+from)\\s+(cases|sla|messaging)\\.' ORDER BY 1",
        [$schema],
    ), 'name');
    $ai = (int) DB::scalar("SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'ai'");

    expect($spam)->toBe(['ai.acceptance_rates'])
        ->and($ai)->toBeGreaterThan(3)
        ->and($writers('ai'))->toBe([])
        // The same search finds the case functions' own writes.
        ->and(count($writers('cases')))->toBeGreaterThan(10);
});

it('keeps the suspected spam tab inside RLS and the exclusion set, for triage officers only', function () {
    $flagged = sqCase('GMS-2019-000831', 'registered', null, 30);
    sqSuggest($flagged);
    sqSuggest($flagged, 'spam', 'rejected', $this->triage);

    expect(sqQueue($this->triage, CaseQueue::SuspectedSpam))->toBe(['GMS-2019-000831']);

    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$flagged, $this->triage->id]);

    expect(sqQueue($this->triage, CaseQueue::SuspectedSpam))->toBe([])
        ->and(fn () => sqQueue($this->officerA, CaseQueue::SuspectedSpam))->toThrow(QueueNotAllowed::class)
        ->and(fn () => sqQueue($this->supervisorA, CaseQueue::SuspectedSpam))->toThrow(QueueNotAllowed::class)
        ->and(CaseQueue::SuspectedSpam->roles())->toBe(['triage_officer']);
});
