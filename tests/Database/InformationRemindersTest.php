<?php

use App\Actions\Messaging\SendInformationReminders;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Reminders for an open information request and the T20 no-reply rule
| (issue #150; sla-escalation.md §1, §7; domain-model.md T7, T20). Synthetic
| data only; every test is rolled back.
*/

const IRR_OFFICE = '00000000-0000-7000-8000-0000000005a1';

/** A staff member with $role over the whole region. */
function irrStaff(string $name, string $role): string
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return $id;
}

/** An open request on the case, made $age ago, with $reminders already sent. */
function irrRequest(string $age, int $reminders = 0, ?string $lastReminderAge = null): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'awaiting_citizen' WHERE id = ?", [test()->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    $message = (string) DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', 'Synthetic: please send the permit number.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [test()->officer, test()->case],
    );
    $last = $reminders === 0 ? 'NULL' : "clock_timestamp() - interval '".($lastReminderAge ?? '2 days')."'";

    return (string) DB::scalar(
        "INSERT INTO messaging.information_requests (case_id, message_id, requested_by, opened_at, reminders_sent, last_reminder_at)
         VALUES (?, ?, ?, clock_timestamp() - ?::interval, ?, {$last}) RETURNING id",
        [test()->case, $message, test()->officer, $age, $reminders],
    );
}

function irrRemind(): mixed
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE gms_worker');
        $sent = DB::scalar('SELECT messaging.send_information_reminders()');
        DB::statement('RESET ROLE');
        DB::commit();

        return $sent;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'SQLSTATE '.$e->getCode();
    }
}

/** T20 as the supervisor, as gms_staff. Returns the code, or 'SQLSTATE …'. */
function irrClose(?string $staffId = null): string
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE gms_staff');
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId ?? test()->supervisor]);
        $code = (string) DB::scalar("SELECT cases.staff_transition(?::uuid, 'close_no_response', 'supervisor')", [test()->case]);
        DB::statement('RESET ROLE');
        DB::select("SELECT set_config('app.staff_id', '', true)");
        DB::commit();

        return $code;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'SQLSTATE '.$e->getCode();
    }
}

function irrChannel(): void
{
    DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels) VALUES (?, '{push}')", [test()->case]);
}

/** A declared shutdown from $from to $to (SQL timestamptz expressions), or still going on. */
function irrShutdown(string $from, ?string $to = null): void
{
    $head = test()->staff('Head '.bin2hex(random_bytes(3)));
    // Each time is read once, so the grant's five minutes hold.
    $from = DB::getPdo()->quote((string) DB::scalar("SELECT ({$from})::text"));
    $to = $to === null ? null : DB::getPdo()->quote((string) DB::scalar("SELECT ({$to})::text"));
    $id = (string) DB::scalar(
        "WITH g AS (INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at)
                    VALUES (?, 'sla.shutdown_declare', {$from}, {$from}::timestamptz + interval '5 minutes') RETURNING id)
         INSERT INTO sla.shutdown_declarations (kind, declared_by, declared_at, started_at, reason, public_note_key, declare_step_up_id)
         SELECT 'internet', ?, {$from}, {$from}, 'Synthetic: mobile internet is off.', 'sla.shutdown.internet', g.id FROM g RETURNING id",
        [$head, $head],
    );
    if ($to !== null) {
        DB::update(
            "WITH g AS (INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at)
                        VALUES (?, 'sla.shutdown_end', {$to}, {$to}::timestamptz + interval '5 minutes') RETURNING id)
             UPDATE sla.shutdown_declarations SET ended_at = {$to}, ended_by = ?, end_recorded_at = {$to},
                    end_reason = 'Synthetic: it is back.', end_step_up_id = (SELECT id FROM g) WHERE id = ?",
            [$head, $head, $id],
        );
    }
}

function irrReminders(string $request): array
{
    return (array) DB::selectOne('SELECT reminders_sent, last_reminder_at IS NOT NULL AS reminded FROM messaging.information_requests WHERE id = ?', [$request]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Irr');
    $this->approver = $this->staff('Approver Irr');
    $this->officer = irrStaff('Officer Irr', 'case_officer');
    $this->supervisor = irrStaff('Supervisor Irr', 'supervisor');
    $this->case = $this->case('HR-2026-IRR01', IRR_OFFICE);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation', notice_tag = 'AB12', locale = 'om' WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
});

describe('reminders', function () {
    it('sends the first on day 5, queues a notice and audits it', function () {
        irrChannel();
        $request = irrRequest('5 days 1 minute');

        expect(irrRemind())->toBe(1)
            ->and(irrReminders($request))->toBe(['reminders_sent' => 1, 'reminded' => true])
            ->and(DB::scalar("SELECT 'reminder' = ANY (events) FROM messaging.notification_outbox WHERE case_id = ? AND status = 'queued'", [test()->case]))->toBeTrue()
            ->and(json_decode((string) DB::scalar("SELECT data FROM audit.events WHERE action = 'information_request.reminded' AND case_id = ?", [test()->case]), true))
            ->toBe(['reminder' => 1]);
    });

    it('waits until day 5', function () {
        $request = irrRequest('4 days 23 hours');

        expect(irrRemind())->toBe(0)
            ->and(irrReminders($request)['reminders_sent'])->toBe(0);
    });

    it('sends the second on day 10, a day after the first at least', function (string $age, string $last, int $expected) {
        $request = irrRequest($age, 1, $last);

        expect(irrRemind())->toBe($expected)
            ->and(irrReminders($request)['reminders_sent'])->toBe(1 + $expected);
    })->with([
        'day 10' => ['10 days 1 minute', '5 days', 1],
        'day 9' => ['9 days 23 hours', '4 days', 0],
        'day 12, first an hour ago' => ['12 days', '1 hour', 0],
        'day 12, first a day ago' => ['12 days', '1 day', 1],
    ]);

    it('moves the reminders on by the time of a declared shutdown', function (string $age, int $expected) {
        irrRequest($age);
        irrShutdown("clock_timestamp() - interval '4 days'", "clock_timestamp() - interval '2 days'");

        expect(irrRemind())->toBe($expected);
    })->with([
        'day 7' => ['7 days 1 minute', 1],
        'day 6' => ['6 days 23 hours', 0],
    ]);

    it('sends no third', function () {
        $request = irrRequest('20 days', 2, '5 days');

        expect(irrRemind())->toBe(0)
            ->and(irrReminders($request)['reminders_sent'])->toBe(2);
    });

    it('sends none for a request that has ended', function () {
        $request = irrRequest('6 days');
        DB::update("UPDATE messaging.information_requests SET ended_at = clock_timestamp(), outcome = 'cancelled' WHERE id = ?", [$request]);

        expect(irrRemind())->toBe(0);
    });

    it('counts a reminder for a case with no channel, which sends nothing', function () {
        $request = irrRequest('6 days');

        expect(irrRemind())->toBe(1)
            ->and(irrReminders($request)['reminders_sent'])->toBe(1)
            ->and(DB::scalar('SELECT count(*) FROM messaging.notification_outbox WHERE case_id = ?', [test()->case]))->toBe(0);
    });

    it('is for the worker only', function (string $role) {
        DB::beginTransaction();
        try {
            DB::statement('SET LOCAL ROLE '.$role);
            DB::select('SELECT messaging.send_information_reminders()');
            $result = 'ran';
        } catch (QueryException $e) {
            $result = 'SQLSTATE '.$e->getCode();
        }
        DB::rollBack();

        expect($result)->toBe('SQLSTATE 42501');
    })->with(['gms_staff', 'gms_citizen']);

    it('runs from the command and the action, as the worker', function () {
        irrRequest('6 days');

        $this->artisan('gms:information-reminders')
            ->expectsOutputToContain('Sent 1 reminder(s).')
            ->assertSuccessful();

        expect($this->asRole('gms_worker', null, fn () => app(SendInformationReminders::class)->handle()))->toBe(0);
    });

    it('keeps the helper functions to the owner', function () {
        expect(DB::select(
            "SELECT p.oid::regprocedure::text AS fn, r AS role FROM pg_proc p CROSS JOIN unnest(ARRAY['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report']) r
             WHERE p.proname IN ('shutdown_time', 'has_notice_channel', 'no_reply_period', 'no_reply_due')
               AND has_function_privilege(r, p.oid, 'EXECUTE')",
        ))->toBe([]);
    });
});

describe('closing with no response (T20)', function () {
    it('waits 14 days and both reminders with a channel', function (string $age, int $reminders, string $expected) {
        irrChannel();
        irrRequest($age, $reminders, '3 days');

        expect(irrClose())->toBe($expected);
    })->with([
        '14 days, both reminders' => ['14 days 1 minute', 2, 'T20'],
        '13 days, both reminders' => ['13 days 23 hours', 2, 'SQLSTATE 55000'],
        '20 days, one reminder' => ['20 days', 1, 'SQLSTATE 55000'],
    ]);

    it('waits 28 days without a channel, with no reminder needed', function (string $age, string $expected) {
        irrRequest($age);

        expect(irrClose())->toBe($expected);
    })->with([
        '28 days' => ['28 days 1 minute', 'T20'],
        '27 days' => ['27 days 23 hours', 'SQLSTATE 55000'],
    ]);

    it('takes the period from the case policy', function () {
        $version = DB::scalar('SELECT id FROM sla.sla_policy_versions LIMIT 1');
        DB::update('UPDATE cases.cases SET sla_policy_version_id = ? WHERE id = ?', [$version, test()->case]);
        DB::statement('ALTER TABLE sla.sla_policy_versions DISABLE TRIGGER USER');
        DB::update('UPDATE sla.sla_policy_versions SET no_reply_days_without_channel = 7 WHERE id = ?', [$version]);
        DB::statement('ALTER TABLE sla.sla_policy_versions ENABLE TRIGGER USER');
        irrRequest('7 days 1 minute');

        expect(irrClose())->toBe('T20');
    });

    it('takes the period with a channel from the case policy too', function () {
        irrChannel();
        $version = DB::scalar('SELECT sla_policy_version_id FROM cases.cases WHERE id = ?', [test()->case]);
        DB::statement('ALTER TABLE sla.sla_policy_versions DISABLE TRIGGER USER');
        DB::update('UPDATE sla.sla_policy_versions SET no_reply_days_with_channel = 7 WHERE id = ?', [$version]);
        DB::statement('ALTER TABLE sla.sla_policy_versions ENABLE TRIGGER USER');
        irrRequest('7 days 1 minute', 2, '1 day');

        expect(irrClose())->toBe('T20');
    });

    it('waits 28 days for a case with no policy version', function (string $age, string $expected) {
        DB::statement('ALTER TABLE cases.cases DISABLE TRIGGER USER');
        DB::update('UPDATE cases.cases SET sla_policy_version_id = NULL WHERE id = ?', [test()->case]);
        DB::statement('ALTER TABLE cases.cases ENABLE TRIGGER USER');
        irrRequest($age);

        expect(irrClose())->toBe($expected);
    })->with([
        '28 days' => ['28 days 1 minute', 'T20'],
        '27 days' => ['27 days 23 hours', 'SQLSTATE 55000'],
    ]);

    it('counts no chosen channel as no channel', function () {
        DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels) VALUES (?, '{}')", [test()->case]);
        irrRequest('15 days', 2, '3 days');

        expect(irrClose())->toBe('SQLSTATE 55000');
    });

    it('does not count an ended request', function () {
        $old = irrRequest('40 days');
        DB::update("UPDATE messaging.information_requests SET ended_at = clock_timestamp() - interval '35 days', outcome = 'cancelled' WHERE id = ?", [$old]);

        expect(irrClose())->toBe('SQLSTATE 55000');
    });

    it('does not count the time of a declared shutdown', function (string $age, string $expected) {
        irrRequest($age);
        // Two overlapping shutdowns, 3 days in all, inside the period.
        irrShutdown("clock_timestamp() - interval '20 days'", "clock_timestamp() - interval '18 days'");
        irrShutdown("clock_timestamp() - interval '19 days'", "clock_timestamp() - interval '17 days'");

        expect(irrClose())->toBe($expected);
    })->with([
        '31 days' => ['31 days 1 minute', 'T20'],
        '30 days' => ['30 days 23 hours', 'SQLSTATE 55000'],
    ]);

    it('is refused without an open request', function () {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET state = 'awaiting_citizen' WHERE id = ?", [test()->case]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");

        expect(irrClose())->toBe('SQLSTATE 55000');
    });

    it('answers a hidden case as not found, never as not yet', function () {
        irrRequest('1 day');
        $outsider = test()->staff('Outsider Irr');
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'supervisor', 'office', '00000000-0000-7000-8000-0000000005b1', ?, ?)",
            [$outsider, test()->granter, test()->approver],
        );
        DB::insert("INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, '00000000-0000-7000-8000-0000000005b1')", [$outsider]);

        expect(irrClose($outsider))->toBe('SQLSTATE P0002');
    });

    it('ends the request as case_closed', function () {
        $request = irrRequest('29 days');

        irrClose();

        expect((array) DB::selectOne('SELECT outcome, ended_at IS NOT NULL AS ended FROM messaging.information_requests WHERE id = ?', [$request]))
            ->toBe(['outcome' => 'case_closed', 'ended' => true])
            ->and(DB::scalar('SELECT closure_reason FROM cases.cases WHERE id = ?', [test()->case]))->toBe('no_response');
    });
});

describe('shutdown time', function () {
    it('counts overlapping shutdowns once, and only inside the window', function (string $from, string $to, string $expected) {
        irrShutdown("'2026-03-01 00:00+03'", "'2026-03-03 00:00+03'");
        irrShutdown("'2026-03-02 00:00+03'", "'2026-03-04 00:00+03'");
        irrShutdown("'2026-03-10 00:00+03'");

        expect(DB::scalar('SELECT sla.shutdown_time(?::timestamptz, ?::timestamptz)', [$from, $to]))->toBe($expected);
    })->with([
        'both overlapping' => ['2026-02-01 00:00+03', '2026-03-05 00:00+03', '3 days'],
        'cut at the start' => ['2026-03-02 12:00+03', '2026-03-05 00:00+03', '1 day 12:00:00'],
        'cut at the end' => ['2026-02-01 00:00+03', '2026-03-01 06:00+03', '06:00:00'],
        'still going on' => ['2026-03-09 00:00+03', '2026-03-12 00:00+03', '2 days'],
        'none' => ['2026-01-01 00:00+03', '2026-01-05 00:00+03', '00:00:00'],
    ]);
});
