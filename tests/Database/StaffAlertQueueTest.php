<?php

use App\Actions\Messaging\QueueStaffAlerts;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The staff alert queue (issue #202; notifications.md §6; Q68, Q69).
| Synthetic staff, numbers and cases only.
*/

const SAQ_OFFICE = '00000000-0000-7000-8000-000000000dc1';
const SAQ_PHONE = '+251911000079';

function saqStaff(string $name): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?)",
        [$id, SAQ_OFFICE, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, SAQ_OFFICE]);

    return StaffUser::query()->findOrFail($id);
}

/** Written as the owner: the choice's own rules are tested in StaffAlertChoicesTest. */
function saqChoose(StaffUser $user, string $channel, string $cadence): void
{
    DB::insert(
        'INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale, phone) VALUES (?, ?, ?, ?, ?)',
        [$user->id, $channel, $cadence, 'am', $channel === 'sms' ? SAQ_PHONE : null],
    );
}

/** A case moved to assigned: an unaccepted assignment to the office, a standing item for its officers. */
function saqCase(string $reference): string
{
    $id = test()->case($reference, SAQ_OFFICE);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'assigned' WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

function saqAccept(string $case, StaffUser $user): void
{
    DB::update('UPDATE cases.assignments SET officer_id = ?, accepted_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$user->id, $case]);
}

/** A case under investigation, on hold for review $days from today in Harar. */
function saqHold(string $reference, StaffUser $user, int $days): void
{
    $case = saqCase($reference);
    saqAccept($case, $user);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    $note = (string) DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', 'Synthetic: a court is hearing the same matter.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [$user->id, $case],
    );
    DB::insert(
        "INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by) VALUES (?, 'court_case', ?, (now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::int, ?)",
        [$case, $note, $days, $user->id],
    );
}

/** An escalation alert to $user at $at: an event item, unread until seen. */
function saqEscalation(string $case, StaffUser $user, string $at): void
{
    $event = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at) VALUES (?, 0, 1, 'threshold', 'at_risk', ?::timestamptz) RETURNING id",
        [$case, $at],
    );
    DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, 1)', [$event, $user->id]);
}

/** A time of day in Harar, $days from today there. */
function saqLocal(string $time, int $days = 0): string
{
    return (string) DB::scalar(
        "SELECT (((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::int) + ?::time) AT TIME ZONE 'Africa/Addis_Ababa'",
        [$days, $time],
    );
}

function saqFromNow(string $interval): string
{
    return (string) DB::scalar('SELECT now() + ?::interval', [$interval]);
}

function saqQueue(string $at): int
{
    return (int) DB::scalar('SELECT messaging.queue_staff_alerts_at(?::timestamptz)', [$at]);
}

/** @return list<string> "cadence channel status count" of $user's alerts, oldest first */
function saqAlerts(StaffUser $user): array
{
    return array_map(
        fn (object $r): string => "{$r->cadence} {$r->channel} {$r->status} {$r->case_count}",
        DB::select('SELECT cadence, channel, status, case_count FROM messaging.staff_alerts WHERE staff_user_id = ? ORDER BY queued_at, id', [$user->id]),
    );
}

function saqSeen(StaffUser $user, string $until): void
{
    DB::insert(
        'INSERT INTO access.staff_notice_reads (staff_user_id, seen_until) VALUES (?, ?::timestamptz) ON CONFLICT (staff_user_id) DO UPDATE SET seen_until = EXCLUDED.seen_until',
        [$user->id, $until],
    );
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function saqState(string $sql, array $bindings = []): string
{
    DB::beginTransaction();
    try {
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Saq');
    $this->approver = $this->staff('Approver Saq');
    DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, 'OFF-SAQ', 'Synthetic office')", [SAQ_OFFICE]);
    $this->me = saqStaff('Officer Saq');
});

it('queues one daily digest a local day, from 07:00, counting cases', function () {
    $other = saqStaff('Other Officer Saq');
    saqChoose($this->me, 'email', 'daily');
    saqChoose($other, 'sms', 'daily');
    $a = saqCase('GMS-2019-003001');
    saqEscalation($a, $this->me, saqFromNow('-1 hour'));
    saqCase('GMS-2019-003002');

    expect(saqQueue(saqLocal('06:59')))->toBe(0)
        ->and(saqAlerts($this->me))->toBe([]);

    $seven = saqLocal('07:00');
    expect(saqQueue($seven))->toBe(2)
        ->and(saqAlerts($this->me))->toBe(['daily email queued 2'])
        ->and(saqAlerts($other))->toBe(['daily sms queued 2'])
        ->and(DB::scalar('SELECT bool_and(queued_at = ?::timestamptz) FROM messaging.staff_alerts', [$seven]))->toBeTrue();

    expect(saqQueue(saqLocal('20:00')))->toBe(0)
        ->and(saqAlerts($this->me))->toHaveCount(1);

    expect(saqQueue(saqLocal('07:00', 1)))->toBe(2)
        ->and(saqAlerts($this->me))->toBe(['daily email queued 2', 'daily email queued 2']);
});

it('marks a day with nothing to tell, so no later digest that day', function () {
    saqChoose($this->me, 'email', 'daily');

    expect(saqQueue(saqLocal('07:00')))->toBe(0)
        ->and(saqAlerts($this->me))->toBe(['daily email empty 0'])
        ->and(DB::scalar('SELECT newest_item_at FROM messaging.staff_alerts WHERE staff_user_id = ?', [$this->me->id]))->toBeNull();

    saqCase('GMS-2019-003003');
    expect(saqQueue(saqLocal('09:00')))->toBe(0)
        ->and(saqQueue(saqLocal('07:00', 1)))->toBe(1)
        ->and(saqAlerts($this->me))->toBe(['daily email empty 0', 'daily email queued 1']);
});

it('counts standing items in the digest even when seen, and events only while unread', function () {
    saqChoose($this->me, 'email', 'daily');
    $seenEvent = saqCase('GMS-2019-003004');
    saqAccept($seenEvent, $this->me);
    saqEscalation($seenEvent, $this->me, saqFromNow('-2 hours'));
    saqCase('GMS-2019-003006');
    saqHold('GMS-2019-003015', $this->me, 0);
    saqHold('GMS-2019-003016', $this->me, 1);
    $other = saqStaff('Proposing Officer Saq');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'supervisor', 'office', ?, ?, ?)",
        [$this->me->id, SAQ_OFFICE, $this->granter, $this->approver],
    );
    $proposed = saqCase('GMS-2019-003019');
    saqAccept($proposed, $other);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'pending_approval' WHERE id = ?", [$proposed]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::insert("INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by) VALUES (?, 'remedied', ?)", [$proposed, $other->id]);
    saqSeen($this->me, (string) DB::scalar('SELECT clock_timestamp()'));
    $unreadEvent = saqCase('GMS-2019-003005');
    saqAccept($unreadEvent, $this->me);
    saqEscalation($unreadEvent, $this->me, saqFromNow('1 hour'));

    // The unread escalation, the unaccepted assignment, today's hold review and the approval waiting.
    expect(saqQueue(saqLocal('07:00')))->toBe(1)
        ->and(saqAlerts($this->me))->toBe(['daily email queued 4']);
});

it('follows a change of cadence on the same day', function () {
    saqChoose($this->me, 'email', 'immediate');
    saqCase('GMS-2019-003017');

    expect(saqQueue(saqLocal('07:00')))->toBe(1);
    DB::update("UPDATE access.staff_alert_choices SET cadence = 'daily' WHERE staff_user_id = ?", [$this->me->id]);
    expect(saqQueue(saqLocal('07:30')))->toBe(1);

    DB::update("UPDATE access.staff_alert_choices SET cadence = 'immediate' WHERE staff_user_id = ?", [$this->me->id]);
    saqEscalation(saqCase('GMS-2019-003018'), $this->me, saqFromNow('1 minute'));
    expect(saqQueue(saqLocal('08:01')))->toBe(1)
        ->and(saqAlerts($this->me))->toBe(['immediate email queued 1', 'daily email queued 1', 'immediate email queued 1']);
});

it('sends immediate alerts at most once an hour, only for unread items newer than the last', function () {
    $other = saqStaff('Other Officer Saq');
    saqChoose($this->me, 'email', 'immediate');
    saqChoose($other, 'email', 'immediate');
    $cases = [];
    foreach (['003007', '003008', '003009', '003010'] as $n) {
        $cases[] = $case = saqCase('GMS-2019-'.$n);
        DB::update('UPDATE cases.assignments SET officer_id = ?, accepted_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$this->me->id, $case]);
    }

    expect(saqQueue(saqFromNow('0 minutes')))->toBe(0);

    $first = saqFromNow('-10 minutes');
    saqEscalation($cases[0], $this->me, $first);
    saqEscalation($cases[0], $other, $first);
    expect(saqQueue(saqFromNow('0 minutes')))->toBe(2)
        ->and(saqAlerts($this->me))->toBe(['immediate email queued 1'])
        ->and(saqAlerts($other))->toBe(['immediate email queued 1'])
        ->and(DB::scalar('SELECT newest_item_at = ?::timestamptz FROM messaging.staff_alerts WHERE staff_user_id = ?', [$first, $this->me->id]))->toBeTrue();

    saqEscalation($cases[1], $this->me, saqFromNow('-5 minutes'));
    saqEscalation($cases[1], $this->me, saqFromNow('-3 minutes'));
    saqEscalation($cases[2], $this->me, saqFromNow('-4 minutes'));
    expect(saqQueue(saqFromNow('59 minutes')))->toBe(0)
        ->and(saqQueue(saqFromNow('61 minutes')))->toBe(1)
        ->and(saqAlerts($this->me))->toBe(['immediate email queued 1', 'immediate email queued 2']);

    expect(saqQueue(saqFromNow('3 hours')))->toBe(0);

    // Seen in the staff site before the next run: nothing to alert.
    saqEscalation($cases[3], $this->me, saqFromNow('-1 minute'));
    saqSeen($this->me, saqFromNow('0 minutes'));
    expect(saqQueue(saqFromNow('5 hours')))->toBe(0)
        ->and(saqAlerts($this->me))->toHaveCount(2);
});

it('takes the day from Harar\'s clock, also before 03:00 there, when the UTC date is a day behind', function () {
    saqChoose($this->me, 'email', 'immediate');
    saqHold('GMS-2019-003020', $this->me, 0);

    expect(saqQueue(saqLocal('01:00')))->toBe(1)
        ->and(saqAlerts($this->me))->toBe(['immediate email queued 1']);
});

it('queues no SMS from 21:00 to 07:00 local, and email at any hour', function () {
    $email = $this->me;
    $sms = saqStaff('Sms Officer Saq');
    $smsDaily = saqStaff('Sms Daily Officer Saq');
    saqChoose($email, 'email', 'immediate');
    saqChoose($sms, 'sms', 'immediate');
    saqChoose($smsDaily, 'sms', 'daily');
    saqCase('GMS-2019-003011');

    expect(saqQueue(saqLocal('21:00')))->toBe(1)
        ->and(saqAlerts($email))->toBe(['immediate email queued 1'])
        ->and(saqAlerts($sms))->toBe([])
        ->and(saqAlerts($smsDaily))->toBe([]);

    expect(saqQueue(saqLocal('06:59', 1)))->toBe(0)
        ->and(saqQueue(saqLocal('07:00', 1)))->toBe(2)
        ->and(saqAlerts($sms))->toBe(['immediate sms queued 1'])
        ->and(saqAlerts($smsDaily))->toBe(['daily sms queued 1']);
});

it('leaves out disabled staff, people without a choice and cases a person is excluded from', function () {
    $other = saqStaff('Other Officer Saq');
    $gone = saqStaff('Gone Officer Saq');
    saqChoose($this->me, 'email', 'daily');
    saqChoose($gone, 'email', 'daily');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$gone->id]);
    saqCase('GMS-2019-003012');
    $excluded = saqCase('GMS-2019-003013');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$excluded, $this->me->id]);

    // The run checks each person in turn, then leaves app.staff_id as it found it.
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$other->id]);
    expect(saqQueue(saqLocal('07:00')))->toBe(1)
        ->and(DB::scalar("SELECT current_setting('app.staff_id', true)"))->toBe($other->id)
        ->and(saqAlerts($this->me))->toBe(['daily email queued 1'])
        ->and(saqAlerts($other))->toBe([])
        ->and(saqAlerts($gone))->toBe([]);

    DB::select("SELECT set_config('app.staff_id', '', true)");
    expect(saqQueue(saqLocal('07:00', 1)))->toBe(1)
        ->and(DB::scalar("SELECT current_setting('app.staff_id', true)"))->toBe('');
});

it('lets only the worker queue, and keeps each alert whole and unchanged', function () {
    saqChoose($this->me, 'email', 'immediate');
    saqCase('GMS-2019-003014');

    $callers = fn (string $function): array => array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report') AND has_function_privilege(r.oid, ?::regprocedure, 'EXECUTE') ORDER BY r.rolname",
        [$function],
    ), 'rolname');
    expect($callers('messaging.queue_staff_alerts()'))->toBe(['gms_worker'])
        ->and($callers('messaging.queue_staff_alerts_at(timestamptz)'))->toBe([])
        ->and(DB::scalar("SELECT count(*) FROM information_schema.role_table_grants WHERE table_schema = 'messaging' AND table_name = 'staff_alerts' AND grantee LIKE 'gms\\_%' AND grantee <> 'gms_owner'"))->toBe(0)
        ->and(DB::scalar("SELECT relforcerowsecurity FROM pg_class WHERE oid = 'messaging.staff_alerts'::regclass"))->toBeTrue();

    expect($this->asRole('gms_worker', null, fn () => app(QueueStaffAlerts::class)->handle()))->toBe(1);
    $this->artisan('gms:staff-alerts-queue')->expectsOutput('Queued 1 staff alert(s).')->assertSuccessful();
    expect(DB::scalar('SELECT queued_at = now() FROM messaging.staff_alerts'))->toBeTrue();

    expect(saqState('UPDATE messaging.staff_alerts SET case_count = 5'))->toBe('55000')
        ->and(saqState('DELETE FROM messaging.staff_alerts'))->toBe('55000')
        ->and(saqState('SELECT messaging.queue_staff_alerts_at(NULL)'))->toBe('22023');

    $insert = 'INSERT INTO messaging.staff_alerts (staff_user_id, cadence, channel, locale, case_count, newest_item_at, status, queued_at) VALUES (?, ?, ?, ?, ?, ?::timestamptz, ?, now())';
    $id = $this->me->id;
    expect(saqState($insert, [$id, 'immediate', 'email', 'am', 0, null, 'empty']))->toBe('23514')
        ->and(saqState($insert, [$id, 'daily', 'email', 'am', 0, null, 'queued']))->toBe('23514')
        ->and(saqState($insert, [$id, 'daily', 'email', 'am', 2, null, 'queued']))->toBe('23514')
        ->and(saqState($insert, [$id, 'daily', 'email', 'am', 0, '2026-12-11 07:00+03', 'empty']))->toBe('23514')
        ->and(saqState($insert, [$id, 'daily', 'push', 'am', 1, '2026-12-11 07:00+03', 'queued']))->toBe('23514')
        ->and(saqState($insert, [$id, 'daily', 'email', 'und', 1, '2026-12-11 07:00+03', 'queued']))->toBe('23514')
        ->and(saqState($insert, [$id, 'hourly', 'email', 'am', 1, '2026-12-11 07:00+03', 'queued']))->toBe('23514')
        ->and(saqState($insert, [$id, 'daily', 'email', 'am', -1, '2026-12-11 07:00+03', 'queued']))->toBe('23514')
        ->and(saqState($insert, [$id, 'daily', 'email', 'am', 1, '2026-12-11 07:00+03', 'sent']))->toBe('23514')
        ->and(saqState($insert, [$id, 'daily', 'email', 'am', 1, '2026-12-11 07:00+03', 'queued']))->toBe('')
        ->and(saqState($insert, [$id, 'daily', 'email', 'am', 0, null, 'empty']))->toBe('');
});
