<?php

use App\Actions\Messaging\ListStaffNotices;
use App\Actions\Messaging\MarkStaffNoticesSeen;
use App\Domain\Messaging\StaffNoticeKind;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The staff notification centre (issue #172; notifications.md §6; Q58),
| read as gms_staff so RLS and the exclusion set apply. Synthetic cases
| only.
*/

const SN_OFFICE_A = '00000000-0000-7000-8000-0000000008a1';
const SN_OFFICE_B = '00000000-0000-7000-8000-0000000008b1';

/** A staff member with one role, scoped to one office or to the region (null). */
function snStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** A case in $state. A routed case passes through assigned, which opens an assignment to the lead office (#164). */
function snCase(string $reference, string $state, ?string $office = SN_OFFICE_A): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    if ($office !== null) {
        DB::update("UPDATE cases.cases SET state = 'assigned' WHERE id = ?", [$id]);
    }
    DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** $officer accepts the open assignment of the case. */
function snAccept(string $caseId, StaffUser $officer): void
{
    DB::update(
        'UPDATE cases.assignments SET officer_id = ?, accepted_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL',
        [$officer->id, $caseId],
    );
}

/** An escalation step $hoursAgo hours ago that alerted $to at $atLevel. */
function snAlert(string $caseId, StaffUser $to, int $atLevel, int $hoursAgo): void
{
    $event = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at)
         VALUES (?, 0, ?, 'threshold', ?, now() - make_interval(hours => ?)) RETURNING id",
        [$caseId, min($atLevel, 1), $atLevel === 0 ? 'half_time' : 'at_risk', $hoursAgo],
    );
    DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, ?)', [$event, $to->id, $atLevel]);
}

/** An information request by $by, answered (or cancelled) $hoursAgo hours ago, or still open. */
function snRequest(string $caseId, StaffUser $by, ?int $hoursAgo, bool $cancelled = false): void
{
    $question = (string) DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', 'Synthetic: when did the meter stop?', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [$by->id, $caseId],
    );
    $answer = $hoursAgo === null || $cancelled ? null : (string) DB::scalar(
        "SELECT messaging.append(c, 'citizen', NULL, NULL, 'Synthetic: last Monday.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [$caseId],
    );
    DB::insert(
        "INSERT INTO messaging.information_requests (case_id, message_id, requested_by, opened_at, ended_at, outcome, answer_message_id)
         VALUES (?, ?, ?, now() - interval '40 days', now() - make_interval(hours => ?),
                 CASE WHEN ? THEN 'cancelled' WHEN ? THEN 'answered' END, ?)",
        [$caseId, $question, $by->id, $hoursAgo, $cancelled && $hoursAgo !== null, $answer !== null, $answer],
    );
}

/** An open hold placed by $by with this review date. */
function snHold(string $caseId, StaffUser $by, string $reviewOn): void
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

/** A resolution proposal by $by, $hoursAgo hours ago, waiting or decided. */
function snProposal(string $caseId, StaffUser $by, int $hoursAgo, ?StaffUser $decidedBy = null): void
{
    DB::insert(
        "INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, proposed_at, decision, decided_by, decided_at)
         VALUES (?, 'remedied', ?, now() - make_interval(hours => ?), CASE WHEN ?::uuid IS NOT NULL THEN 'returned' END, ?::uuid,
                 CASE WHEN ?::uuid IS NOT NULL THEN now() END)",
        [$caseId, $by->id, $hoursAgo, $decidedBy?->id, $decidedBy?->id, $decidedBy?->id],
    );
}

/** An interim reply by $by on the running resolution clock, $hoursAgo hours ago. */
function snInterimReply(string $caseId, StaffUser $by, int $hoursAgo): string
{
    return (string) DB::scalar(
        "INSERT INTO sla.interim_replies (case_id, clock_id, reason_code, explanation, explanation_language, new_due_date, sent_by, sent_at)
         SELECT ?, k.id, 'complex_matter', 'Synthetic: the matter needs a field visit.', 'en', sla.local_day(k.due_at) + 5, ?, now() - make_interval(hours => ?)
         FROM sla.case_clocks k WHERE k.case_id = ? AND k.kind = 'resolution' AND k.stopped_at IS NULL RETURNING id",
        [$caseId, $by->id, $hoursAgo, $caseId],
    );
}

/** @return array{seen_until: ?string, unread: int, items: list<array{kind: StaffNoticeKind, case_id: string, reference: string, at: string, level: ?int, unread: bool}>} */
function snNotices(StaffUser $user, ?string $today = null): array
{
    return test()->asRole('gms_staff', null, fn () => (new ListStaffNotices)->handle(
        $user, $today === null ? null : CarbonImmutable::parse($today),
    ));
}

/** @return list<string> "kind reference" per item, newest first */
function snFeed(StaffUser $user, ?string $today = null): array
{
    return array_map(fn (array $item): string => $item['kind']->value.' '.$item['reference'], snNotices($user, $today)['items']);
}

function snToday(int $days = 0): string
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->addDays($days)->toDateString();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sn');
    $this->approver = $this->staff('Approver Sn');
    $this->officerA = snStaff('Officer A Sn', 'case_officer', SN_OFFICE_A);
    $this->officerA2 = snStaff('Officer A2 Sn', 'case_officer', SN_OFFICE_A);
    $this->officerB = snStaff('Officer B Sn', 'case_officer', SN_OFFICE_B);
    $this->supervisorA = snStaff('Supervisor A Sn', 'supervisor', SN_OFFICE_A);
});

it('lists my escalation alerts, reminders included, newest first', function () {
    $case = snCase('GMS-2019-000901', 'investigation');
    snAccept($case, $this->officerA);
    snAlert($case, $this->officerA, 0, 5);
    snAlert($case, $this->supervisorA, 1, 2);

    $notices = snNotices($this->supervisorA);
    expect(snFeed($this->officerA))->toBe(['escalation GMS-2019-000901'])
        ->and(array_keys($notices['items'][0]))->toBe(['kind', 'case_id', 'reference', 'at', 'level', 'unread'])
        ->and($notices['items'][0])->toMatchArray(['kind' => StaffNoticeKind::Escalation, 'case_id' => $case, 'level' => 1, 'unread' => true])
        ->and($notices)->toMatchArray(['seen_until' => null, 'unread' => 1])
        ->and(snFeed($this->officerA2))->toBe([]);
});

it('tells the case officers of an office about a case nobody has accepted', function () {
    snCase('GMS-2019-000911', 'assigned');
    $accepted = snCase('GMS-2019-000912', 'assigned');
    snAccept($accepted, $this->officerA2);
    snCase('GMS-2019-000913', 'assigned', SN_OFFICE_B);
    snCase('GMS-2019-000914', 'triage', null);
    // transferred to office B before anyone in A accepted it
    $moved = snCase('GMS-2019-000915', 'assigned');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET lead_office_id = ? WHERE id = ?', [SN_OFFICE_B, $moved]);
    // sent back to triage and assigned again: only the open assignment counts
    $again = snCase('GMS-2019-000916', 'assigned');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'triage' WHERE id = ?", [$again]);
    DB::update("UPDATE cases.cases SET state = 'assigned' WHERE id = ?", [$again]);
    snAccept($again, $this->officerA2);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    // a supervisor in office A, but a case officer only in office B
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'supervisor', 'office', ?, ?, ?)",
        [$this->officerB->id, SN_OFFICE_A, $this->granter, $this->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$this->officerB->id, SN_OFFICE_A]);

    expect(snFeed($this->officerA))->toBe(['assignment GMS-2019-000911'])
        ->and(snFeed($this->officerB))->toBe(['assignment GMS-2019-000915', 'assignment GMS-2019-000913'])
        // supervisors approve; they are not asked to accept
        ->and(snFeed($this->supervisorA))->toBe([]);

    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->officerB->id]);
    expect(snFeed($this->officerB))->toBe([]);
});

it('tells me when the citizen answers my request, or one on a case I hold', function () {
    $mine = snCase('GMS-2019-000921', 'investigation');
    snAccept($mine, $this->officerA2);
    snRequest($mine, $this->officerA, 3);
    $held = snCase('GMS-2019-000922', 'investigation');
    snAccept($held, $this->officerA);
    snRequest($held, $this->supervisorA, 1);
    $open = snCase('GMS-2019-000923', 'awaiting_citizen');
    snAccept($open, $this->officerA);
    snRequest($open, $this->officerA, null);
    // officer A2 held it before it went back to triage; officer A holds it now
    $passed = snCase('GMS-2019-000925', 'investigation');
    snAccept($passed, $this->officerA2);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'triage' WHERE id = ?", [$passed]);
    DB::update("UPDATE cases.cases SET state = 'assigned' WHERE id = ?", [$passed]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    snAccept($passed, $this->officerA);
    snRequest($passed, $this->supervisorA, 4);
    $cancelled = snCase('GMS-2019-000924', 'investigation');
    snAccept($cancelled, $this->officerA);
    snRequest($cancelled, $this->officerA, 2, cancelled: true);

    expect(snFeed($this->officerA))->toBe(['information_answered GMS-2019-000922', 'information_answered GMS-2019-000921', 'information_answered GMS-2019-000925'])
        ->and(snFeed($this->supervisorA))->toBe(['information_answered GMS-2019-000922', 'information_answered GMS-2019-000925'])
        ->and(snFeed($this->officerA2))->toBe(['information_answered GMS-2019-000921']);
});

it('reminds the officer and the person who placed the hold on its review date', function () {
    $due = snCase('GMS-2019-000931', 'on_hold');
    snAccept($due, $this->officerA);
    snHold($due, $this->supervisorA, snToday());
    $later = snCase('GMS-2019-000932', 'on_hold');
    snAccept($later, $this->officerA);
    snHold($later, $this->supervisorA, snToday(3));

    expect(snFeed($this->officerA))->toBe(['hold_review_due GMS-2019-000931'])
        ->and(snFeed($this->supervisorA))->toBe(['hold_review_due GMS-2019-000931'])
        ->and(snFeed($this->officerA2))->toBe([])
        ->and(snFeed($this->officerA, snToday(3)))->toBe(['hold_review_due GMS-2019-000932', 'hold_review_due GMS-2019-000931'])
        // the start of the review day in Addis Ababa (UTC+3)
        ->and(snNotices($this->officerA)['items'][0]['at'])->toBe(snToday(-1).' 21:00:00+00');

    DB::update('UPDATE cases.holds SET ended_at = clock_timestamp(), outcome = ? WHERE case_id = ?', ['resumed', $due]);
    expect(snFeed($this->officerA, snToday(3)))->toBe(['hold_review_due GMS-2019-000932']);
});

it('keeps items for 30 days, but a hold review for as long as it is due', function () {
    $case = snCase('GMS-2019-000941', 'on_hold');
    snAccept($case, $this->officerA);
    snAlert($case, $this->officerA, 0, 31 * 24);
    snAlert($case, $this->officerA, 0, 29 * 24);
    snHold($case, $this->supervisorA, snToday());

    expect(snFeed($this->officerA, snToday(40)))->toBe(['hold_review_due GMS-2019-000941', 'escalation GMS-2019-000941']);
});

it('never shows a case I am excluded from or cannot see', function () {
    $case = snCase('GMS-2019-000951', 'investigation');
    snAccept($case, $this->officerA);
    snAlert($case, $this->officerA, 0, 1);
    snRequest($case, $this->officerA, 2);
    snCase('GMS-2019-000952', 'assigned');

    expect(snFeed($this->officerA))->toBe(['assignment GMS-2019-000952', 'escalation GMS-2019-000951', 'information_answered GMS-2019-000951']);

    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$case, $this->officerA->id]);
    expect(snFeed($this->officerA))->toBe(['assignment GMS-2019-000952']);
});

it('counts unread items after my mark, and the mark only moves on', function () {
    $case = snCase('GMS-2019-000961', 'investigation');
    snAccept($case, $this->officerA);
    snAlert($case, $this->officerA, 0, 5);

    // outside asRole, which rolls back; the role limits are tested below
    $mark = (new MarkStaffNoticesSeen)->handle($this->officerA);
    // after the mark (in a test, now() is the start of the transaction)
    snAlert($case, $this->officerA, 1, -1);
    $notices = snNotices($this->officerA);

    expect($notices['seen_until'])->toBe($mark)
        ->and($notices['unread'])->toBe(1)
        ->and(array_column($notices['items'], 'unread'))->toBe([true, false])
        ->and(snNotices($this->officerA2)['seen_until'])->toBeNull();

    DB::update("UPDATE access.staff_notice_reads SET seen_until = now() + interval '1 hour' WHERE staff_user_id = ?", [$this->officerA->id]);
    $later = (string) DB::scalar('SELECT seen_until FROM access.staff_notice_reads WHERE staff_user_id = ?', [$this->officerA->id]);
    expect((new MarkStaffNoticesSeen)->handle($this->officerA))->toBe($later)
        ->and(snNotices($this->officerA)['unread'])->toBe(0);
});

it('lets staff change their mark only through the function, for themselves', function () {
    expect($this->asRole('gms_staff', $this->officerA->id, fn () => DB::scalar('SELECT access.mark_notices_seen()')))->not->toBeNull();
    (new MarkStaffNoticesSeen)->handle($this->officerA);

    expect(fn () => $this->asRole('gms_staff', $this->officerA->id, fn () => DB::update('UPDATE access.staff_notice_reads SET seen_until = now()')))
        ->toThrow(QueryException::class)
        ->and(fn () => $this->asRole('gms_staff', null, fn () => DB::select('SELECT access.mark_notices_seen()')))
        ->toThrow(QueryException::class, 'no signed-in staff member')
        ->and($this->asRole('gms_staff', $this->officerA2->id, fn () => DB::select('SELECT * FROM access.staff_notice_reads')))->toBe([])
        ->and($this->asRole('gms_staff', $this->officerA->id, fn () => count(DB::select('SELECT * FROM access.staff_notice_reads'))))->toBe(1)
        ->and(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT access.mark_notices_seen()')))
        ->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => $this->asRole('gms_worker', $this->officerA->id, fn () => DB::select('SELECT access.mark_notices_seen()')))
        ->toThrow(QueryException::class, 'permission denied');
});

it('lists approvals waiting for supervisors and office heads, never their own (issue #182)', function () {
    $head = snStaff('Head A Sn', 'office_head', SN_OFFICE_A);
    $supervisorB = snStaff('Supervisor B Sn', 'supervisor', SN_OFFICE_B);
    snProposal(snCase('GMS-2019-000951', 'pending_approval'), $this->officerA, 5);
    snProposal(snCase('GMS-2019-000952', 'pending_approval'), $this->supervisorA, 4);
    snInterimReply(snCase('GMS-2019-000953', 'investigation'), $this->officerA, 3);
    snInterimReply(snCase('GMS-2019-000954', 'investigation'), $this->supervisorA, 2);
    $extended = snCase('GMS-2019-000955', 'investigation');
    $reply = snInterimReply($extended, $this->officerA, 1);
    DB::insert(
        "INSERT INTO sla.extensions (clock_id, interim_reply_id, seq, days, approved_by, approver_level) SELECT clock_id, id, 1, 5, ?, 'supervisor' FROM sla.interim_replies WHERE id = ?",
        [$this->supervisorA->id, $reply],
    );
    $stopped = snCase('GMS-2019-000956', 'investigation');
    snInterimReply($stopped, $this->officerA, 1);
    DB::update("UPDATE sla.case_clocks SET stopped_at = clock_timestamp(), met_original = true WHERE case_id = ? AND kind = 'resolution'", [$stopped]);
    snProposal(snCase('GMS-2019-000957', 'pending_approval'), $this->officerA, 1, decidedBy: $head);
    snProposal(snCase('GMS-2019-000958', 'pending_approval', SN_OFFICE_B), $this->officerB, 1);

    $approvals = fn (StaffUser $user): array => array_values(array_filter(snFeed($user), fn (string $item): bool => str_starts_with($item, 'approval_waiting ')));

    expect($approvals($this->supervisorA))->toBe(['approval_waiting GMS-2019-000953', 'approval_waiting GMS-2019-000951'])
        ->and($approvals($head))->toBe([
            'approval_waiting GMS-2019-000954', 'approval_waiting GMS-2019-000953',
            'approval_waiting GMS-2019-000952', 'approval_waiting GMS-2019-000951',
        ])
        ->and($approvals($this->officerA))->toBe([])
        ->and($approvals($this->officerA2))->toBe([])
        ->and($approvals($supervisorB))->toBe(['approval_waiting GMS-2019-000958']);

    $item = snNotices($this->supervisorA)['items'][0];
    expect($item['kind'])->toBe(StaffNoticeKind::ApprovalWaiting)
        ->and($item['level'])->toBeNull()
        ->and($item['unread'])->toBeTrue();
});

it('keeps an approval for as long as it waits', function () {
    snProposal(snCase('GMS-2019-000961', 'pending_approval'), $this->officerA, 24 * 40);
    snInterimReply(snCase('GMS-2019-000962', 'investigation'), $this->officerA, 24 * 45);
    snProposal(snCase('GMS-2019-000963', 'pending_approval'), $this->officerA, 24 * 50, decidedBy: $this->supervisorA);

    expect(snFeed($this->supervisorA))->toBe(['approval_waiting GMS-2019-000961', 'approval_waiting GMS-2019-000962']);
});
