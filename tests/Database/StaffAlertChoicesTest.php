<?php

use App\Actions\Messaging\SetStaffAlerts;
use App\Actions\Messaging\ShowStaffAlerts;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Staff alert choices and the shared feed (issue #200; notifications.md
| §6; Q68). Synthetic staff, numbers and cases only: the numbers are in
| the Ethiopian format but invented.
*/

const SAC_OFFICE_A = '00000000-0000-7000-8000-000000000da1';
const SAC_OFFICE_B = '00000000-0000-7000-8000-000000000db1';
const SAC_PHONE = '+251911000078';

/** A staff member with one role, scoped to one office or to the region (null). */
function sacStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    sacGrant($id, $role, $office);
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function sacGrant(string $staffId, string $role, ?string $office = null): void
{
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$staffId, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
}

/** Outside asRole, which rolls back; the role limits are tested below. */
function sacSet(StaffUser $user, ?string $channel, ?string $cadence = 'daily', ?string $locale = 'am', ?string $phone = null): void
{
    (new SetStaffAlerts)->handle($user, $channel, $cadence, $locale, $phone, '192.0.2.70');
}

function sacChoice(StaffUser $user): ?object
{
    return DB::selectOne('SELECT channel, cadence, locale, phone FROM access.staff_alert_choices WHERE staff_user_id = ?', [$user->id]);
}

/** A case in $state that passed through assigned, which opens an assignment to its lead office (#164). */
function sacCase(string $reference, string $state, string $office = SAC_OFFICE_A): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'assigned' WHERE id = ?", [$id]);
    DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** "kind reference" of the items messaging.staff_notice_items gives $user, run as the owner, outside RLS. */
function sacItems(StaffUser $user): array
{
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$user->id]);
    $items = array_map(
        fn (object $r): string => $r->kind.' '.$r->reference,
        DB::select('SELECT kind, reference FROM messaging.staff_notice_items(current_date) ORDER BY kind, reference'),
    );
    DB::select("SELECT set_config('app.staff_id', '', true)");

    return $items;
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function sacState(string $sql, array $bindings = [], ?string $role = null): string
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
    $this->granter = $this->staff('Granter Sac');
    $this->approver = $this->staff('Approver Sac');
    foreach ([SAC_OFFICE_A => 'OFF-SAC-A', SAC_OFFICE_B => 'OFF-SAC-B'] as $id => $code) {
        DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, ?, 'Synthetic office')", [$id, $code]);
    }
    $this->officer = sacStaff('Officer Sac', 'case_officer', SAC_OFFICE_A);
    $this->other = sacStaff('Other Officer Sac', 'case_officer', SAC_OFFICE_A);
});

it('keeps each person\'s channel, cadence and language, and the number only for SMS', function () {
    sacSet($this->officer, 'sms', 'daily', 'om', SAC_PHONE);
    expect((array) sacChoice($this->officer))->toBe(['channel' => 'sms', 'cadence' => 'daily', 'locale' => 'om', 'phone' => SAC_PHONE]);

    $first = DB::scalar('SELECT chosen_at FROM access.staff_alert_choices WHERE staff_user_id = ?', [$this->officer->id]);
    sacSet($this->officer, 'email', 'immediate', 'har', SAC_PHONE);
    expect((array) sacChoice($this->officer))->toBe(['channel' => 'email', 'cadence' => 'immediate', 'locale' => 'har', 'phone' => null])
        ->and(DB::scalar('SELECT chosen_at > ?::timestamptz FROM access.staff_alert_choices WHERE staff_user_id = ?', [$first, $this->officer->id]))->toBeTrue()
        ->and(sacChoice($this->other))->toBeNull();

    $events = DB::select(
        "SELECT actor_kind, actor_ref, actor_role, case_id, subject, data, source_ip::text AS ip FROM audit.events
         WHERE action = 'staff.alerts_changed' ORDER BY id"
    );
    expect(array_map(fn (object $e): array => (array) $e, $events))->toBe([
        ['actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => null, 'case_id' => null,
            'subject' => 'access.staff_users:'.$this->officer->id, 'data' => '{"locale": "om", "cadence": "daily", "channel": "sms"}', 'ip' => '192.0.2.70/32'],
        ['actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => null, 'case_id' => null,
            'subject' => 'access.staff_users:'.$this->officer->id, 'data' => '{"locale": "har", "cadence": "immediate", "channel": "email"}', 'ip' => '192.0.2.70/32'],
    ]);
});

it('turns the alerts off, and records it only when they were on', function () {
    sacSet($this->other, null);
    expect(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'staff.alerts_changed'"))->toBe(0);

    sacSet($this->officer, 'email');
    sacSet($this->officer, null, null, null);
    expect(sacChoice($this->officer))->toBeNull()
        ->and(DB::scalar("SELECT data FROM audit.events WHERE action = 'staff.alerts_changed' ORDER BY id DESC LIMIT 1"))->toBe('{"channel": null}');
});

it('refuses an unknown channel, cadence or language, and SMS without an Ethiopian mobile number', function () {
    $bad = [
        ['fax', 'daily', 'am', null], ['email', 'weekly', 'am', null], ['email', null, 'am', null],
        ['email', 'daily', 'fr', null], ['email', 'daily', null, null],
        ['sms', 'daily', 'am', null], ['sms', 'daily', 'am', '0911000078'], ['sms', 'daily', 'am', '+251811000078'],
        ['sms', 'daily', 'am', '+25191100007'], ['sms', 'daily', 'am', '+2519110000781'], ['sms', 'daily', 'am', '+251911000078 '],
    ];
    foreach ($bad as [$channel, $cadence, $locale, $phone]) {
        expect(fn () => sacSet($this->officer, $channel, $cadence, $locale, $phone))->toThrow(InvalidArgumentException::class);
    }
    expect(sacChoice($this->officer))->toBeNull();

    sacSet($this->officer, 'sms', 'immediate', 'en', '+251711000078');
    expect(sacChoice($this->officer)->phone)->toBe('+251711000078');
});

it('shows a person their own choice, with only the end of the number', function () {
    expect($this->asRole('gms_staff', null, fn () => (new ShowStaffAlerts)->handle($this->officer)))->toBeNull();

    sacSet($this->officer, 'sms', 'daily', 'om', SAC_PHONE);
    $shown = $this->asRole('gms_staff', null, fn () => (new ShowStaffAlerts)->handle($this->officer));
    expect(array_diff_key($shown, ['chosen_at' => true]))->toBe(['channel' => 'sms', 'cadence' => 'daily', 'locale' => 'om', 'phone_ending' => '78'])
        ->and($this->asRole('gms_staff', null, fn () => (new ShowStaffAlerts)->handle($this->other)))->toBeNull();
});

it('lets staff read and change only their own choice, and only through the function', function () {
    sacSet($this->officer, 'sms', 'daily', 'om', SAC_PHONE);

    expect($this->asRole('gms_staff', $this->other->id, fn () => DB::select('SELECT * FROM access.staff_alert_choices')))->toBe([])
        ->and($this->asRole('gms_staff', $this->officer->id, fn () => count(DB::select('SELECT * FROM access.staff_alert_choices'))))->toBe(1)
        ->and(fn () => $this->asRole('gms_staff', null, fn () => DB::select("SELECT access.set_staff_alerts('email', 'daily', 'am', NULL, NULL)")))
        ->toThrow(QueryException::class, 'no signed-in staff member')
        ->and(fn () => (new SetStaffAlerts)->handle(StaffUser::query()->findOrFail($this->staff('Nobody Sac')), 'email', 'daily', 'am'))
        ->not->toThrow(TransitionRefused::class);

    foreach (["UPDATE access.staff_alert_choices SET phone = '+251911000099'", 'DELETE FROM access.staff_alert_choices',
        "INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale) VALUES ('{$this->other->id}', 'email', 'daily', 'am')"] as $sql) {
        expect(fn () => $this->asRole('gms_staff', $this->officer->id, fn () => DB::statement($sql)))->toThrow(QueryException::class, 'permission denied');
    }

    foreach (['gms_citizen', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
        expect(sacState('SELECT * FROM access.staff_alert_choices', role: $role))->toBe('42501')
            ->and(sacState("SELECT access.set_staff_alerts('email', 'daily', 'am', NULL, NULL)", role: $role))->toBe('42501')
            ->and(sacState('SELECT * FROM messaging.staff_notice_items(current_date)', role: $role))->toBe('42501');
    }

    $callers = fn (string $function): array => array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report') AND has_function_privilege(r.oid, ?::regprocedure, 'EXECUTE') ORDER BY r.rolname",
        [$function],
    ), 'rolname');
    expect($callers('messaging.staff_notice_items(date)'))->toBe(['gms_staff'])
        ->and($callers('access.set_staff_alerts(text, text, text, text, inet)'))->toBe(['gms_staff']);

    expect(DB::scalar("SELECT relforcerowsecurity FROM pg_class WHERE oid = 'access.staff_alert_choices'::regclass"))->toBeTrue()
        ->and(array_map(fn (object $r): string => $r->grantee.':'.$r->privilege_type, DB::select(
            "SELECT grantee, privilege_type FROM information_schema.role_table_grants
             WHERE table_schema = 'access' AND table_name = 'staff_alert_choices' AND grantee <> 'gms_owner' ORDER BY grantee, privilege_type"
        )))->toBe(['gms_staff:SELECT']);
});

it('keeps a choice whole in the table itself', function () {
    $insert = 'INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale, phone) VALUES (?, ?, ?, ?, ?)';
    $id = $this->officer->id;

    expect(sacState($insert, [$id, 'sms', 'daily', 'am', null]))->toBe('23514')
        ->and(sacState($insert, [$id, 'email', 'daily', 'am', SAC_PHONE]))->toBe('23514')
        ->and(sacState($insert, [$id, 'sms', 'daily', 'am', '0911000078']))->toBe('23514')
        ->and(sacState($insert, [$id, 'push', 'daily', 'am', null]))->toBe('23514')
        ->and(sacState($insert, [$id, 'email', 'hourly', 'am', null]))->toBe('23514')
        ->and(sacState($insert, [$id, 'email', 'daily', 'und', null]))->toBe('23514')
        ->and(sacState($insert, [$id, 'sms', 'daily', 'am', SAC_PHONE]))->toBe('')
        ->and(sacState($insert, [$id, 'email', 'immediate', 'har', null]))->toBe('');
});

it('checks each item\'s case itself, so a person never gets an item they are excluded from', function () {
    $me = $this->officer;
    sacGrant($me->id, 'supervisor', SAC_OFFICE_A);

    $escalated = sacCase('GMS-2019-002001', 'investigation');
    $event = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, 0, 1, 'threshold', 'at_risk') RETURNING id",
        [$escalated],
    );
    DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, 1)', [$event, $me->id]);
    DB::update('UPDATE cases.assignments SET officer_id = ?, accepted_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$this->other->id, $escalated]);

    $unaccepted = sacCase('GMS-2019-002002', 'assigned');

    $answered = sacCase('GMS-2019-002003', 'investigation');
    DB::update('UPDATE cases.assignments SET officer_id = ?, accepted_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$me->id, $answered]);
    $question = (string) DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', 'Synthetic: when did the meter stop?', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [$this->other->id, $answered],
    );
    $answer = (string) DB::scalar("SELECT messaging.append(c, 'citizen', NULL, NULL, 'Synthetic: last Monday.', 'en', NULL) FROM cases.cases c WHERE c.id = ?", [$answered]);
    DB::insert(
        "INSERT INTO messaging.information_requests (case_id, message_id, requested_by, opened_at, ended_at, outcome, answer_message_id)
         VALUES (?, ?, ?, now() - interval '2 days', now() - interval '1 hour', 'answered', ?)",
        [$answered, $question, $this->other->id, $answer],
    );

    $held = sacCase('GMS-2019-002004', 'investigation');
    DB::update('UPDATE cases.assignments SET officer_id = ?, accepted_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$this->other->id, $held]);
    $note = (string) DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'supervisor', 'Synthetic: a court is hearing the same matter.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [$me->id, $held],
    );
    DB::insert("INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by) VALUES (?, 'court_case', ?, current_date, ?)", [$held, $note, $me->id]);

    $proposed = sacCase('GMS-2019-002005', 'pending_approval');
    DB::update('UPDATE cases.assignments SET officer_id = ?, accepted_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$this->other->id, $proposed]);
    DB::insert("INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by) VALUES (?, 'remedied', ?)", [$proposed, $this->other->id]);

    $replied = sacCase('GMS-2019-002006', 'investigation');
    DB::update('UPDATE cases.assignments SET officer_id = ?, accepted_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$this->other->id, $replied]);
    DB::insert(
        "INSERT INTO sla.interim_replies (case_id, clock_id, reason_code, explanation, explanation_language, new_due_date, sent_by)
         SELECT ?, k.id, 'complex_matter', 'Synthetic: the matter needs a field visit.', 'en', sla.local_day(k.due_at) + 5, ?
         FROM sla.case_clocks k WHERE k.case_id = ? AND k.kind = 'resolution' AND k.stopped_at IS NULL",
        [$replied, $this->other->id, $replied],
    );

    // A hold review stays while it is due, past 30 days; one due tomorrow is not yet an item.
    foreach (['GMS-2019-002008' => -40, 'GMS-2019-002009' => 1] as $reference => $days) {
        $hold = sacCase($reference, 'investigation');
        DB::update('UPDATE cases.assignments SET officer_id = ?, accepted_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$this->other->id, $hold]);
        $note = (string) DB::scalar(
            "SELECT messaging.append(c, 'staff', ?::uuid, 'supervisor', 'Synthetic: a court is hearing the same matter.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
            [$me->id, $hold],
        );
        DB::insert('INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by) VALUES (?, \'court_case\', ?, current_date + ?::int, ?)', [$hold, $note, $days, $me->id]);
    }

    // Out of scope: an alert on another office's case.
    $elsewhere = sacCase('GMS-2019-002007', 'investigation', SAC_OFFICE_B);
    $event = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason) VALUES (?, 0, 1, 'threshold', 'at_risk') RETURNING id",
        [$elsewhere],
    );
    DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, 1)', [$event, $me->id]);

    $all = [
        'approval_waiting GMS-2019-002005', 'approval_waiting GMS-2019-002006', 'assignment GMS-2019-002002',
        'escalation GMS-2019-002001', 'hold_review_due GMS-2019-002004', 'hold_review_due GMS-2019-002008',
        'information_answered GMS-2019-002003',
    ];
    expect(sacItems($me))->toBe($all);

    // The same items in the staff RLS context.
    $feed = $this->asRole('gms_staff', $me->id, fn () => array_map(
        fn (object $r): string => $r->kind.' '.$r->reference,
        DB::select('SELECT kind, reference FROM messaging.staff_notice_items(current_date) ORDER BY kind, reference'),
    ));
    expect($feed)->toBe($all);

    foreach ([$escalated, $unaccepted, $answered, $held, $proposed, $replied] as $i => $case) {
        DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$case, $me->id]);
        expect(sacItems($me))->toHaveCount(6 - $i);
    }
    expect(sacItems($me))->toBe(['hold_review_due GMS-2019-002008']);
});
