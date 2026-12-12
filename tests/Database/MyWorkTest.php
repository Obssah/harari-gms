<?php

use App\Actions\Cases\ShowMyWork;
use App\Domain\Cases\QueueNotAllowed;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| My work (screen C02; issue #303; Q112), read as gms_staff so RLS and
| the exclusion set apply. Synthetic staff and cases only.
*/

const MYW_OFFICE_A = '00000000-0000-7000-8000-0000000007a1';
const MYW_OFFICE_B = '00000000-0000-7000-8000-0000000007b1';

/** A staff member with one role in force, scoped to one office or to the region (null). */
function mywStaff(string $name, string $role, ?string $office = MYW_OFFICE_A): StaffUser
{
    $id = test()->staff($name);
    mywGrant($id, $role, $office);

    return StaffUser::query()->findOrFail($id);
}

function mywGrant(string $staffId, string $role, ?string $office = MYW_OFFICE_A): void
{
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$staffId, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$staffId, $office]);
}

/** A case registered $daysAgo days ago (its clocks start then), in $state since $stateDaysAgo days, accepted by $officer. */
function mywCase(string $reference, string $state, int $daysAgo, int $stateDaysAgo, ?StaffUser $officer, string $office = MYW_OFFICE_A): string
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
        [$state, $stateDaysAgo, $state, $state, $id],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, CASE WHEN ? THEN clock_timestamp() END)',
        [$id, $office, $officer?->id, $officer !== null],
    );

    return $id;
}

/** An interim reply on the case's running resolution clock, sent by $by. */
function mywInterimReply(string $caseId, StaffUser $by): void
{
    DB::insert(
        "INSERT INTO sla.interim_replies (case_id, clock_id, reason_code, explanation, explanation_language, new_due_date, sent_by)
         SELECT ?, k.id, 'complex_matter', 'Synthetic: the matter needs a field visit.', 'en', sla.local_day(k.due_at) + 5, ?
         FROM sla.case_clocks k WHERE k.case_id = ? AND k.kind = 'resolution' AND k.stopped_at IS NULL",
        [$caseId, $by->id, $caseId],
    );
}

/**
 * My work as $user sees it under RLS.
 *
 * @return array{clocks: list<array<string, mixed>>, interim_replies_due: list<array<string, mixed>>, queues: array<string, int>, escalations: list<array<string, mixed>>}
 */
function mywShow(StaffUser $user, ?string $today = null): array
{
    return test()->asRole('gms_staff', null, fn (): array => app(ShowMyWork::class)->handle(
        $user, $today === null ? null : CarbonImmutable::parse($today),
    ));
}

/** An open hold on the case, to be reviewed in $days days (Addis Ababa). */
function mywHold(string $caseId, StaffUser $by, int $days): void
{
    $message = (string) DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'supervisor', 'Synthetic: a court is hearing the same matter.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [$by->id, $caseId],
    );
    DB::insert(
        "INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by) VALUES (?, 'court_case', ?, ?::date, ?)",
        [$caseId, $message, CarbonImmutable::now('Africa/Addis_Ababa')->addDays($days)->toDateString(), $by->id],
    );
}

/** @return list<string> "reference clock health" for each clock */
function mywClocks(StaffUser $user): array
{
    return array_map(
        fn (array $c): string => "{$c['reference']} {$c['clock']} {$c['health']}",
        mywShow($user)['clocks'],
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Myw');
    $this->approver = $this->staff('Approver Myw');
    $this->officer = mywStaff('Officer Myw', 'case_officer');
    $this->colleague = mywStaff('Colleague Myw', 'case_officer');
    $this->supervisor = mywStaff('Supervisor Myw', 'supervisor');
});

it('lists the running deadlines of my accepted open cases, soonest due first', function () {
    mywCase('GMS-2019-003001', 'investigation', 18, 17, $this->officer);
    mywCase('GMS-2019-003002', 'investigation', 3, 2, $this->officer);
    mywCase('GMS-2019-003003', 'investigation', 25, 24, $this->officer);
    // the first response (3 working days) long breached; the resolution clock at risk
    mywCase('GMS-2019-003004', 'assigned', 20, 19, $this->officer);
    // the appeal decision (30 days) breached
    mywCase('GMS-2019-003005', 'appeal', 60, 35, $this->officer);
    // not mine, not accepted, closed, or only the citizen's rating window runs
    mywCase('GMS-2019-003006', 'investigation', 18, 17, $this->colleague);
    mywCase('GMS-2019-003007', 'investigation', 18, 17, null);
    mywCase('GMS-2019-003008', 'closed', 40, 1, $this->officer);
    mywCase('GMS-2019-003009', 'resolved', 40, 20, $this->officer);
    // past half its time, short of the at-risk share
    mywCase('GMS-2019-003017', 'investigation', 13, 12, $this->officer);
    // on hold since the day after registration: its due time moves with the pause
    mywCase('GMS-2019-003018', 'on_hold', 18, 17, $this->officer);
    // handed to a colleague: my assignment ended
    $handed = mywCase('GMS-2019-003019', 'investigation', 18, 17, $this->officer);
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$handed]);
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$handed, MYW_OFFICE_A, $this->colleague->id]);

    expect(mywClocks($this->officer))->toBe([
        'GMS-2019-003004 first_response breached',
        'GMS-2019-003005 appeal breached',
        'GMS-2019-003003 resolution breached',
        'GMS-2019-003004 resolution at_risk',
        'GMS-2019-003001 resolution at_risk',
        'GMS-2019-003017 resolution on_track',
        'GMS-2019-003002 resolution on_track',
        'GMS-2019-003018 resolution on_track',
    ])->and(mywClocks($this->colleague))->toBe(['GMS-2019-003006 resolution at_risk', 'GMS-2019-003019 resolution at_risk']);

    $clocks = mywShow($this->officer)['clocks'];
    $live = fn (string $reference): object => DB::selectOne(
        "SELECT c.id, sla.clock_due_at(k, now())::text AS due, round(sla.clock_used_pct(k, now()), 1)::float8 AS pct
         FROM sla.case_clocks k JOIN cases.cases c ON c.id = k.case_id
         WHERE c.reference = ? AND k.kind = 'resolution'",
        [$reference],
    );
    $atRisk = $live('GMS-2019-003001');
    expect($clocks[4]['case_id'])->toBe($atRisk->id)
        ->and($clocks[4]['state'])->toBe('investigation')
        ->and($clocks[4]['due_at'])->toBe($atRisk->due)
        ->and($clocks[4]['used_pct'])->toBe((float) $atRisk->pct)
        ->and($clocks[4]['used_pct'])->toBeGreaterThanOrEqual(75.0)->toBeLessThan(100.0)
        ->and($clocks[7]['state'])->toBe('on_hold')
        ->and($clocks[7]['due_at'])->toBe($live('GMS-2019-003018')->due);
});

it('says an interim reply is due on a resolution clock at risk or breached, until one is sent', function () {
    mywCase('GMS-2019-003011', 'investigation', 18, 17, $this->officer);
    $breached = mywCase('GMS-2019-003012', 'investigation', 25, 24, $this->officer);
    mywCase('GMS-2019-003013', 'investigation', 3, 2, $this->officer);
    // a breached first response or appeal is no reason for an interim reply
    mywCase('GMS-2019-003014', 'assigned', 20, 19, $this->officer);
    mywCase('GMS-2019-003015', 'appeal', 60, 35, $this->officer);

    $due = fn (): array => array_column(mywShow($this->officer)['interim_replies_due'], 'reference');
    expect($due())->toBe(['GMS-2019-003012', 'GMS-2019-003014', 'GMS-2019-003011']);

    $flags = array_map(fn (array $c): string => "{$c['reference']} {$c['clock']} ".($c['interim_reply_due'] ? 'due' : '-'), mywShow($this->officer)['clocks']);
    expect($flags)->toBe([
        'GMS-2019-003014 first_response -',
        'GMS-2019-003015 appeal -',
        'GMS-2019-003012 resolution due',
        'GMS-2019-003014 resolution due',
        'GMS-2019-003011 resolution due',
        'GMS-2019-003013 resolution -',
    ]);

    mywInterimReply($breached, $this->officer);
    expect($due())->toBe(['GMS-2019-003014', 'GMS-2019-003011']);
});

it('leaves out a case I am excluded from, moved out of my scope or tombstoned', function () {
    $excluded = mywCase('GMS-2019-003021', 'investigation', 18, 17, $this->officer);
    mywCase('GMS-2019-003022', 'investigation', 18, 17, $this->officer, MYW_OFFICE_B);
    $tombstoned = mywCase('GMS-2019-003023', 'investigation', 18, 17, $this->officer);
    mywCase('GMS-2019-003024', 'investigation', 18, 17, $this->officer);

    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$excluded, $this->officer->id]);
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$tombstoned]);

    expect(mywClocks($this->officer))->toBe(['GMS-2019-003024 resolution at_risk']);
});

it('counts each queue tab the person may open, and lists the cases escalated to them', function () {
    mywCase('GMS-2019-003031', 'investigation', 18, 17, $this->officer);
    mywCase('GMS-2019-003032', 'investigation', 3, 2, $this->officer);
    mywCase('GMS-2019-003033', 'assigned', 1, 1, null);
    $escalated = mywCase('GMS-2019-003034', 'investigation', 25, 24, $this->colleague);
    $event = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at)
         VALUES (?, 0, 1, 'threshold', 'at_risk', now() - interval '1 day') RETURNING id",
        [$escalated],
    );
    DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, 1)', [$event, $this->supervisor->id]);
    DB::update('UPDATE cases.cases SET escalation_level = 1 WHERE id = ?', [$escalated]);
    mywHold(mywCase('GMS-2019-003035', 'on_hold', 3, 2, $this->colleague), $this->supervisor, 5);

    $officer = mywShow($this->officer);
    expect($officer['queues'])->toBe([
        'my_cases' => 2,
        'not_accepted' => 1,
        'awaiting_citizen' => 0,
        'on_hold_review_due' => 0,
        'at_risk_or_breached' => 2,
    ])->and($officer['escalations'])->toBe([])
        ->and(mywShow($this->officer, CarbonImmutable::now('Africa/Addis_Ababa')->addDays(5)->toDateString())['queues']['on_hold_review_due'])->toBe(1);

    $supervisor = mywShow($this->supervisor);
    expect($supervisor['queues'])->toBe([
        'not_accepted' => 1,
        'awaiting_citizen' => 0,
        'on_hold_review_due' => 0,
        'at_risk_or_breached' => 2,
        'escalated_to_me' => 1,
        'approvals' => 0,
    ])->and(array_column($supervisor['escalations'], 'reference'))->toBe(['GMS-2019-003034'])
        ->and($supervisor['clocks'])->toBe([])
        ->and($supervisor['interim_replies_due'])->toBe([]);
});

it('is open to triage officers and office heads, with their own tabs', function () {
    $triage = mywStaff('Triage Myw', 'triage_officer');
    $head = mywStaff('Head Myw', 'office_head');
    $handler = mywStaff('Handler Myw', 'independent_queue_handler', null);

    expect(array_keys(mywShow($triage)['queues']))->toBe(['triage', 'suspected_spam'])
        ->and(array_keys(mywShow($head)['queues']))->toBe(['at_risk_or_breached', 'escalated_to_me', 'approvals'])
        ->and(array_keys(mywShow($handler)['queues']))->toBe(['my_cases', 'independent_queue']);
});

it('refuses staff without a case-handling role in force', function (string $role) {
    $other = mywStaff('Other Myw', $role, null);

    expect(fn () => mywShow($other))->toThrow(QueueNotAllowed::class, 'My work is not for this person.');
})->with(['translator', 'administrator', 'appellate_officer', 'dpo', 'grievance_office_head']);

it('refuses a case officer whose role has ended or whose account is disabled', function () {
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->officer->id]);
    expect(fn () => mywShow($this->officer))->toThrow(QueueNotAllowed::class);

    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->colleague->id]);
    expect(fn () => mywShow($this->colleague))->toThrow(QueueNotAllowed::class);
});

it('is not callable by citizens or the worker', function (string $role) {
    expect(fn () => $this->asRole($role, null, fn () => DB::select('SELECT * FROM cases.my_work_clocks()')))
        ->toThrow(QueryException::class, 'permission denied');
})->with(['gms_citizen', 'gms_worker']);
