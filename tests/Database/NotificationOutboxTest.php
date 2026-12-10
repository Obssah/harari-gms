<?php

use App\Actions\Intake\RegisterCase;
use App\Domain\Intake\Submission;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The notification outbox and notice preferences (issue #141;
| notifications.md §3, §4, §7, §10). Synthetic data only; every test is
| rolled back. Times are local (Africa/Addis_Ababa, UTC+3) unless they say
| otherwise.
*/

const NOX_GENERIC = 'citizen.notice.generic';
const NOX_DISCREET = 'citizen.notice.discreet';

/** Run as $role (with $staffId for staff) and keep what it did; 'SQLSTATE …' when refused. */
function noxAs(string $role, ?string $staffId, Closure $callback): mixed
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.$role);
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId ?? '']);
        $result = $callback();
        DB::statement('RESET ROLE');
        DB::select("SELECT set_config('app.staff_id', '', true)");
        DB::commit();

        return $result;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'SQLSTATE '.$e->getCode();
    }
}

function noxOwner(Closure $callback): mixed
{
    return noxAs('gms_owner', null, $callback);
}

function noxStaff(string $name, string $role): string
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return $id;
}

/** A sealed contact for the case, as confidential filing leaves it. */
function noxContact(string $caseId, string $channel): void
{
    DB::insert(
        "INSERT INTO identity.vault_contacts (case_id, channel, contact_enc, key_id, wrapped_dek) VALUES (?, ?, 'v1.a.b.c', 'contact-kek', 'k')",
        [$caseId, $channel],
    );
}

/** @return list<object>|string */
function noxSet(string $caseId, string $proof, ?bool $sms = null, ?bool $email = null, ?bool $push = null, ?bool $discreet = null): mixed
{
    return noxAs('gms_citizen', null, fn () => DB::select(
        'SELECT * FROM citizen.set_notice_preferences(?::uuid, ?, ?::boolean, ?::boolean, ?::boolean, ?::boolean)',
        [$caseId, $proof, $sms, $email, $push, $discreet],
    ));
}

/** @return list<object>|string */
function noxGet(string $caseId, string $proof): mixed
{
    return noxAs('gms_citizen', null, fn () => DB::select('SELECT * FROM citizen.notice_preferences(?::uuid, ?)', [$caseId, $proof]));
}

/** Queue $event at a local time, as the trigger does at clock time. */
function noxQueue(string $caseId, string $event, string $localTime): int
{
    return (int) DB::scalar("SELECT messaging.queue_notice(?::uuid, ?, (?::timestamp AT TIME ZONE 'Africa/Addis_Ababa'))", [$caseId, $event, $localTime]);
}

/** An audit event, as cases.apply_transition or messaging.append write it. */
function noxAudit(string $caseId, string $action, array $data): void
{
    DB::select(
        "SELECT audit.append('system', NULL, NULL, ?, ?::uuid, 'cases.cases:' || ?, ?::jsonb, NULL)",
        [$action, $caseId, $caseId, json_encode($data)],
    );
}

/** @return list<object> */
function noxRows(string $caseId, ?string $channel = null): array
{
    return DB::select(
        "SELECT o.*, to_char(o.available_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS local_available
         FROM messaging.notification_outbox o WHERE o.case_id = ? AND (?::text IS NULL OR o.channel = ?) ORDER BY o.channel, o.queued_at",
        [$caseId, $channel, $channel],
    );
}

/** @return list<string> */
function noxEvents(object $row): array
{
    return array_values(array_filter(explode(',', trim((string) $row->events, '{}'))));
}

/** Move a notice on as the sender will. */
function noxMark(string $id, string $status): mixed
{
    return noxOwner(fn () => DB::update(
        'UPDATE messaging.notification_outbox SET status = ?, status_changed_at = clock_timestamp() WHERE id = ?',
        [$status, $id],
    ));
}

function noxSent(string $id): void
{
    noxMark($id, 'sending');
    noxMark($id, 'sent');
}

function noxForce(string $caseId, array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [...array_values($columns), $caseId]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Nox');
    $this->approver = $this->staff('Approver Nox');

    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a delayed permit.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;
});

describe('preferences', function () {
    it('starts with every external channel off and discreet mode by category', function () {
        $prefs = noxGet($this->case, $this->proof);

        expect($prefs)->toHaveCount(1)
            ->and((array) $prefs[0])->toBe([
                'sms' => false, 'email' => false, 'push' => false, 'discreet' => false,
                'discreet_by_default' => true, 'has_sms_contact' => false, 'has_email_contact' => false,
            ]);

        foreach (['sensitive' => true, 'sea_sh' => true, 'senior_official' => false, 'normal' => false] as $sensitivity => $discreet) {
            noxForce($this->case, ['sensitivity' => $sensitivity]);
            expect(noxGet($this->case, $this->proof)[0]->discreet)->toBe($discreet);
        }
    });

    it('lets the citizen choose push, and SMS or email only with a sealed contact', function () {
        expect(noxSet($this->case, $this->proof, sms: true))->toBe('SQLSTATE 55000')
            ->and(noxSet($this->case, $this->proof, email: true))->toBe('SQLSTATE 55000')
            ->and(DB::scalar('SELECT count(*) FROM messaging.notice_preferences'))->toBe(0);

        $prefs = noxSet($this->case, $this->proof, push: true);
        expect($prefs[0]->push)->toBeTrue()->and($prefs[0]->sms)->toBeFalse();

        noxContact($this->case, 'sms');
        $prefs = noxSet($this->case, $this->proof, sms: true);
        expect([$prefs[0]->sms, $prefs[0]->email, $prefs[0]->push, $prefs[0]->has_sms_contact, $prefs[0]->has_email_contact])
            ->toBe([true, false, true, true, false])
            ->and(noxSet($this->case, $this->proof, email: true))->toBe('SQLSTATE 55000');
    });

    it('keeps a setting given as NULL, and keeps an explicit discreet choice over the default', function () {
        noxSet($this->case, $this->proof, push: true, discreet: false);
        noxForce($this->case, ['sensitivity' => 'sea_sh']);
        $prefs = noxGet($this->case, $this->proof)[0];

        expect([$prefs->push, $prefs->discreet, $prefs->discreet_by_default])->toBe([true, false, false]);

        $prefs = noxSet($this->case, $this->proof, discreet: true)[0];
        expect([$prefs->push, $prefs->discreet, $prefs->discreet_by_default])->toBe([true, true, false]);
    });

    it('keeps an explicit discreet choice when another setting is saved', function () {
        noxSet($this->case, $this->proof, push: true, discreet: false);
        noxForce($this->case, ['sensitivity' => 'sea_sh']);

        $prefs = noxSet($this->case, $this->proof, push: false)[0];
        expect([$prefs->push, $prefs->discreet, $prefs->discreet_by_default])->toBe([false, false, false]);
    });

    it('needs the proof of the case', function () {
        $other = app(RegisterCase::class)->handle(new Submission(
            channel: 'web', locale: 'am', description: 'Another synthetic complaint about water supply.', descriptionLanguage: 'en',
        ), '583920');

        expect(noxGet($this->case, 'not-a-proof'))->toBe('SQLSTATE P0002')
            ->and(noxSet($this->case, $other->proof, push: true))->toBe('SQLSTATE P0002')
            ->and(DB::scalar('SELECT count(*) FROM messaging.notice_preferences'))->toBe(0);
    });

    it('records the change in the audit log without any contact', function () {
        noxContact($this->case, 'email');
        noxSet($this->case, $this->proof, email: true, push: true);

        $event = DB::selectOne("SELECT * FROM audit.events WHERE case_id = ? AND action = 'notice.preferences_changed'", [$this->case]);
        expect($event->actor_kind)->toBe('citizen')
            ->and($event->actor_ref)->toBeNull()
            ->and($event->source_ip)->toBeNull()
            ->and(json_decode($event->data, true))->toBe(['sms' => false, 'push' => true, 'email' => true, 'cancelled' => 0]);
    });

    it('is never deleted and stays with its case', function () {
        noxSet($this->case, $this->proof, push: true);

        expect(noxOwner(fn () => DB::delete('DELETE FROM messaging.notice_preferences WHERE case_id = ?', [$this->case])))->toBe('SQLSTATE 55000')
            ->and(noxOwner(fn () => DB::update('UPDATE messaging.notice_preferences SET case_id = uuidv7() WHERE case_id = ?', [$this->case])))->toBe('SQLSTATE 55000')
            ->and(noxOwner(fn () => DB::update('UPDATE messaging.notice_preferences SET sms = true WHERE case_id = ?', [$this->case])))->toBe('SQLSTATE 55000');
    });
});

describe('queueing', function () {
    beforeEach(function () {
        noxContact($this->case, 'sms');
        noxContact($this->case, 'email');
    });

    it('queues nothing while no channel is chosen', function () {
        noxAudit($this->case, 'case.state_changed', ['transition' => 't9']);

        expect(noxRows($this->case))->toBe([]);
    });

    it('writes one row per chosen channel, with the template, the case locale and no text or contact', function () {
        noxSet($this->case, $this->proof, sms: true, push: true);
        expect(noxQueue($this->case, 't9', '2026-12-14 10:00'))->toBe(2);

        $rows = noxRows($this->case);
        expect(array_map(fn ($r) => [$r->channel, $r->template, $r->locale, noxEvents($r), $r->status, $r->local_available], $rows))->toBe([
            ['push', NOX_GENERIC, 'om', ['t9'], 'queued', '2026-12-14 10:15'],
            ['sms', NOX_GENERIC, 'om', ['t9'], 'queued', '2026-12-14 10:15'],
        ])
            ->and(DB::select(
                "SELECT column_name FROM information_schema.columns WHERE table_schema = 'messaging' AND table_name = 'notification_outbox' ORDER BY ordinal_position",
            ))->toEqual(array_map(fn ($c) => (object) ['column_name' => $c], [
                'id', 'case_id', 'channel', 'template', 'locale', 'events', 'queued_at', 'last_event_at',
                'available_at', 'status', 'status_changed_at', 'created_at', 'updated_at',
            ]));
    });

    it('queues the generic notice for the events of notifications.md §4, and none for the others', function (array $data, bool $queues) {
        noxSet($this->case, $this->proof, push: true);
        noxAudit($this->case, 'case.state_changed', $data);

        $rows = noxRows($this->case);
        expect(count($rows))->toBe($queues ? 1 : 0);
        if ($queues) {
            expect(noxEvents($rows[0]))->toBe([$data['transition']]);
        }
    })->with([
        'T3' => [['transition' => 't3', 'action' => 'route_case'], true],
        'T4' => [['transition' => 't4', 'action' => 'close_early'], true],
        'T6' => [['transition' => 't6', 'action' => 'transfer_case'], true],
        'T7' => [['transition' => 't7', 'action' => 'request_information'], true],
        'T8 cancelled by the officer' => [['transition' => 't8', 'action' => 'cancel_request'], true],
        'T9' => [['transition' => 't9', 'action' => 'put_on_hold'], true],
        'T10' => [['transition' => 't10', 'action' => 'resume_case'], true],
        'T12' => [['transition' => 't12', 'action' => 'approve_resolution'], true],
        'T14' => [['transition' => 't14', 'action' => 'lodge_appeal'], true],
        'T16' => [['transition' => 't16', 'action' => 'lodge_appeal'], true],
        'T17' => [['transition' => 't17', 'action' => 'uphold_appeal'], true],
        'T18' => [['transition' => 't18', 'action' => 'dismiss_appeal'], true],
        'T20' => [['transition' => 't20', 'action' => 'close_no_response'], true],
        'T21' => [['transition' => 't21', 'action' => 'merge_case'], true],
        'T22' => [['transition' => 't22', 'action' => 'reopen_case'], true],
        'T2' => [['transition' => 't2', 'action' => 'start_triage'], false],
        'T5' => [['transition' => 't5', 'action' => 'accept_case'], false],
        'T8 answered by the citizen' => [['transition' => 't8', 'action' => 'provide_information'], false],
        'T11' => [['transition' => 't11', 'action' => 'propose_resolution'], false],
        'T13' => [['transition' => 't13', 'action' => 'return_proposal'], false],
        'T15' => [['transition' => 't15', 'action' => 'close_after_rating'], false],
        'T19' => [['transition' => 't19', 'action' => 'withdraw_case'], false],
        'no transition' => [['action' => 'route_case'], false],
    ]);

    it('queues a notice for a staff message, not for the citizen\'s own', function () {
        noxSet($this->case, $this->proof, push: true);

        noxAudit($this->case, 'message.posted', ['author_kind' => 'citizen']);
        noxAudit($this->case, 'message.posted', ['author_kind' => 'system']);
        noxAudit($this->case, 'case.opened', ['transition' => 't3']);
        expect(noxRows($this->case))->toBe([]);

        noxAudit($this->case, 'message.posted', ['author_kind' => 'staff']);
        expect(noxEvents(noxRows($this->case)[0]))->toBe(['staff_message']);
    });

    it('queues in the transaction of the real transition, and one notice for T7 with its question', function () {
        $officer = noxStaff('Officer Nox', 'case_officer');
        noxForce($this->case, ['state' => 'investigation']);
        noxSet($this->case, $this->proof, push: true);

        $request = noxAs('gms_staff', $officer, fn () => DB::scalar(
            "SELECT messaging.request_information(?::uuid, 'Synthetic: please send the permit number.', 'en', NULL)", [$this->case],
        ));
        expect($request)->not->toStartWith('SQLSTATE');

        $rows = noxRows($this->case);
        expect($rows)->toHaveCount(1)
            ->and(noxEvents($rows[0]))->toBe(['t7', 'staff_message'])
            ->and(DB::scalar("SELECT available_at >= queued_at + interval '15 minutes' FROM messaging.notification_outbox WHERE id = ?", [$rows[0]->id]))->toBeTrue();

        // The citizen's answer (T8) and message send nothing new.
        noxAs('gms_citizen', null, fn () => DB::scalar(
            "SELECT citizen.provide_information(?::uuid, ?, 'Synthetic: the number is 0000.', 'om')", [$this->case, $this->proof],
        ));
        expect(noxEvents(noxRows($this->case)[0]))->toBe(['t7', 'staff_message']);
    });

    it('writes nothing when the change rolls back', function () {
        $officer = noxStaff('Officer Nox', 'case_officer');
        noxForce($this->case, ['state' => 'investigation']);
        noxSet($this->case, $this->proof, push: true);

        DB::beginTransaction();
        DB::statement('SET LOCAL ROLE gms_staff');
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$officer]);
        DB::scalar("SELECT messaging.request_information(?::uuid, 'Synthetic question.', 'en', NULL)", [$this->case]);
        DB::rollBack();

        expect(noxRows($this->case))->toBe([]);
    });

    it('lets later events join the queued notice: five events, one notice', function () {
        noxSet($this->case, $this->proof, push: true);

        foreach (['t3' => '10:00', 'staff_message' => '10:03', 't9' => '10:07', 't10' => '10:12', 'staff_message ' => '10:14'] as $event => $time) {
            noxQueue($this->case, trim($event), '2026-12-14 '.$time);
        }

        $rows = noxRows($this->case);
        expect($rows)->toHaveCount(1)
            ->and(noxEvents($rows[0]))->toBe(['t3', 'staff_message', 't9', 't10'])
            ->and($rows[0]->local_available)->toBe('2026-12-14 10:15')
            ->and(DB::scalar("SELECT to_char(last_event_at AT TIME ZONE 'Africa/Addis_Ababa', 'HH24:MI') FROM messaging.notification_outbox WHERE id = ?", [$rows[0]->id]))
            ->toBe('10:14');

        // Once it has gone, the next event starts a new notice.
        noxSent($rows[0]->id);
        noxQueue($this->case, 't12', '2026-12-14 10:20');
        $rows = noxRows($this->case);
        expect($rows)->toHaveCount(2)
            ->and(noxEvents($rows[1]))->toBe(['t12'])
            ->and($rows[1]->local_available)->toBe('2026-12-14 10:35');
    });

    it('sends at most 3 notices a local day per channel; the rest wait for the next day', function () {
        noxSet($this->case, $this->proof, sms: true, push: true);

        foreach (['08:00' => '08:15', '12:00' => '12:15', '16:00' => '16:15'] as $time => $due) {
            noxQueue($this->case, 't9', '2026-12-14 '.$time);
            foreach (noxRows($this->case) as $row) {
                if ($row->status === 'queued') {
                    expect([$row->channel, $row->local_available])->toBe([$row->channel, '2026-12-14 '.$due]);
                    noxSent($row->id);
                }
            }
        }
        noxQueue($this->case, 't10', '2026-12-14 17:00');

        $waiting = DB::select(
            "SELECT channel, to_char(available_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS at FROM messaging.notification_outbox WHERE case_id = ? AND status = 'queued' ORDER BY channel",
            [$this->case],
        );
        expect(array_map(fn ($r) => [$r->channel, $r->at], $waiting))->toBe([
            ['push', '2026-12-15 00:00'],
            ['sms', '2026-12-15 07:00'],
        ]);
    });

    it('does not count cancelled notices toward the day', function () {
        noxSet($this->case, $this->proof, push: true);

        foreach (['08:00', '12:00', '16:00'] as $time) {
            noxQueue($this->case, 't9', '2026-12-14 '.$time);
            $queued = collect(noxRows($this->case))->firstWhere('status', 'queued');
            noxMark($queued->id, 'cancelled');
        }
        noxQueue($this->case, 't10', '2026-12-14 17:00');

        expect(collect(noxRows($this->case))->firstWhere('status', 'queued')->local_available)->toBe('2026-12-14 17:15');
    });

    it('sends no SMS from 21:00 to 07:00 local; other channels go on time', function (string $at, string $sms, string $push) {
        noxSet($this->case, $this->proof, sms: true, push: true);
        noxQueue($this->case, 't9', $at);

        expect(array_map(fn ($r) => [$r->channel, $r->local_available], noxRows($this->case)))->toBe([
            ['push', $push],
            ['sms', $sms],
        ]);
    })->with([
        'evening, before quiet hours' => ['2026-12-14 20:40', '2026-12-14 20:55', '2026-12-14 20:55'],
        'exactly at nine' => ['2026-12-14 20:45', '2026-12-15 07:00', '2026-12-14 21:00'],
        'pushed into quiet hours by the wait' => ['2026-12-14 20:50', '2026-12-15 07:00', '2026-12-14 21:05'],
        'at night' => ['2026-12-14 23:30', '2026-12-15 07:00', '2026-12-14 23:45'],
        'after midnight' => ['2026-12-15 03:00', '2026-12-15 07:00', '2026-12-15 03:15'],
        'just before seven' => ['2026-12-15 06:45', '2026-12-15 07:00', '2026-12-15 07:00'],
        'morning' => ['2026-12-15 06:50', '2026-12-15 07:05', '2026-12-15 07:05'],
    ]);

    it('skips a chosen SMS or email channel whose contact is gone', function (string $gone, string $kept) {
        noxSet($this->case, $this->proof, sms: true, email: true);
        DB::delete('DELETE FROM identity.vault_contacts WHERE case_id = ? AND channel = ?', [$this->case, $gone]);

        noxQueue($this->case, 't9', '2026-12-14 10:00');

        expect(array_column(noxRows($this->case), 'channel'))->toBe([$kept]);
    })->with([
        'email contact gone' => ['email', 'sms'],
        'SMS contact gone' => ['sms', 'email'],
    ]);

    it('keeps the latest event time when an earlier event joins', function () {
        noxSet($this->case, $this->proof, push: true);
        noxQueue($this->case, 't3', '2026-12-14 10:05');
        noxQueue($this->case, 't9', '2026-12-14 10:02');

        $rows = noxRows($this->case);
        expect($rows)->toHaveCount(1)
            ->and(noxEvents($rows[0]))->toBe(['t3', 't9'])
            ->and(DB::scalar("SELECT to_char(last_event_at AT TIME ZONE 'Africa/Addis_Ababa', 'HH24:MI') FROM messaging.notification_outbox WHERE id = ?", [$rows[0]->id]))
            ->toBe('10:05');
    });

    it('uses Amharic when the case has no locale', function () {
        noxForce($this->case, ['locale' => null]);
        noxSet($this->case, $this->proof, push: true);
        noxQueue($this->case, 't9', '2026-12-14 10:00');

        expect(noxRows($this->case)[0]->locale)->toBe('am');
    });
});

describe('cancelling', function () {
    beforeEach(function () {
        noxContact($this->case, 'sms');
        noxContact($this->case, 'email');
        noxSet($this->case, $this->proof, sms: true, email: true, push: true);
        noxQueue($this->case, 't9', '2026-12-14 10:00');
    });

    it('cancels the queued notices of a channel turned off, and only those', function () {
        $prefs = noxSet($this->case, $this->proof, sms: false);

        expect($prefs[0]->sms)->toBeFalse()
            ->and(array_map(fn ($r) => [$r->channel, $r->status], noxRows($this->case)))->toBe([
                ['email', 'queued'], ['push', 'queued'], ['sms', 'cancelled'],
            ])
            ->and(DB::scalar("SELECT data->>'cancelled' FROM audit.events WHERE case_id = ? AND action = 'notice.preferences_changed' ORDER BY id DESC LIMIT 1", [$this->case]))
            ->toBe('1');

        // A new event queues nothing on it.
        noxQueue($this->case, 't10', '2026-12-14 10:05');
        expect(collect(noxRows($this->case, 'sms'))->pluck('status')->all())->toBe(['cancelled']);
    });

    it('cancels every queued generic notice when discreet mode goes on, and the next one is discreet', function () {
        noxSet($this->case, $this->proof, discreet: true);

        expect(array_unique(array_column(noxRows($this->case), 'status')))->toBe(['cancelled']);

        noxQueue($this->case, 't10', '2026-12-14 10:05');
        $queued = collect(noxRows($this->case))->where('status', 'queued');
        expect($queued)->toHaveCount(3)
            ->and($queued->pluck('template')->unique()->values()->all())->toBe([NOX_DISCREET]);

        // Switching it off leaves the discreet notices queued; later events join them.
        noxSet($this->case, $this->proof, discreet: false);
        noxQueue($this->case, 't12', '2026-12-14 10:06');
        $queued = collect(noxRows($this->case))->where('status', 'queued');
        expect($queued)->toHaveCount(3)
            ->and($queued->pluck('template')->unique()->values()->all())->toBe([NOX_DISCREET])
            ->and(noxEvents($queued->first()))->toBe(['t10', 't12']);
    });

    it('cancels the queued generic notices when the case becomes sensitive, unless the citizen chose otherwise', function () {
        noxForce($this->case, ['sensitivity' => 'sea_sh']);
        expect(array_unique(array_column(noxRows($this->case), 'status')))->toBe(['cancelled']);

        noxForce($this->case, ['sensitivity' => 'normal']);
        noxSet($this->case, $this->proof, discreet: false);
        noxQueue($this->case, 't10', '2026-12-14 10:05');
        noxForce($this->case, ['sensitivity' => 'sensitive']);
        expect(collect(noxRows($this->case))->where('status', 'queued'))->toHaveCount(3);
    });

    it('leaves a notice that is already being sent', function () {
        $sms = noxRows($this->case, 'sms')[0];
        noxMark($sms->id, 'sending');

        $prefs = noxSet($this->case, $this->proof, sms: false);

        expect($prefs)->toBeArray()
            ->and($prefs[0]->sms)->toBeFalse()
            ->and(noxRows($this->case, 'sms')[0]->status)->toBe('sending');
    });
});

describe('the outbox row', function () {
    beforeEach(function () {
        noxSet($this->case, $this->proof, push: true);
        noxQueue($this->case, 't9', '2026-12-14 10:00');
        $this->row = noxRows($this->case)[0];
    });

    it('is never deleted and keeps its case, channel, template and locale', function () {
        $id = $this->row->id;

        $other = app(RegisterCase::class)->handle(new Submission(
            channel: 'web', locale: 'am', description: 'Another synthetic complaint about water supply.', descriptionLanguage: 'en',
        ), '583920')->caseId;

        expect(noxOwner(fn () => DB::delete('DELETE FROM messaging.notification_outbox WHERE id = ?', [$id])))->toBe('SQLSTATE 55000');
        foreach (["template = 'citizen.notice.discreet'", "locale = 'en'", "channel = 'sms'", 'queued_at = queued_at - interval \'1 hour\'', "case_id = '{$other}'"] as $set) {
            expect(noxOwner(fn () => DB::update("UPDATE messaging.notification_outbox SET {$set} WHERE id = ?", [$id])))->toBe('SQLSTATE 55000');
        }
    });

    it('moves its status one way, each change with its time', function () {
        $id = $this->row->id;

        expect(noxMark($id, 'sent'))->toBe('SQLSTATE 55000')
            ->and(noxMark($id, 'failed'))->toBe('SQLSTATE 55000')
            ->and(noxOwner(fn () => DB::update("UPDATE messaging.notification_outbox SET status = 'sending' WHERE id = ?", [$id])))->toBe('SQLSTATE 55000')
            ->and(noxMark($id, 'sending'))->toBe(1)
            ->and(noxMark($id, 'cancelled'))->toBe('SQLSTATE 55000')
            ->and(noxMark($id, 'queued'))->toBe(1)
            ->and(noxMark($id, 'sending'))->toBe(1)
            ->and(noxMark($id, 'failed'))->toBe(1);

        foreach (['queued', 'sending', 'sent', 'cancelled'] as $status) {
            expect(noxMark($id, $status))->toBe('SQLSTATE 55000');
        }
    });

    it('only gains events, and only while queued', function () {
        $id = $this->row->id;

        expect(noxOwner(fn () => DB::update("UPDATE messaging.notification_outbox SET events = '{t10}' WHERE id = ?", [$id])))->toBe('SQLSTATE 55000')
            ->and(noxOwner(fn () => DB::update("UPDATE messaging.notification_outbox SET available_at = available_at - interval '1 minute' WHERE id = ?", [$id])))->toBe('SQLSTATE 55000')
            ->and(noxOwner(fn () => DB::update("UPDATE messaging.notification_outbox SET events = '{t9,t10}' WHERE id = ?", [$id])))->toBe(1);

        noxMark($id, 'sending');
        expect(noxOwner(fn () => DB::update("UPDATE messaging.notification_outbox SET events = '{t9,t10,t12}' WHERE id = ?", [$id])))->toBe('SQLSTATE 55000')
            ->and(noxOwner(fn () => DB::update("UPDATE messaging.notification_outbox SET available_at = available_at + interval '1 minute' WHERE id = ?", [$id])))->toBe('SQLSTATE 55000');
    });

    it('is claimed only while the case still allows it', function () {
        noxOwner(fn () => DB::update('UPDATE messaging.notice_preferences SET push = false WHERE case_id = ?', [$this->case]));
        expect(noxMark($this->row->id, 'sending'))->toBe('SQLSTATE 55000');

        noxOwner(fn () => DB::update('UPDATE messaging.notice_preferences SET push = true, discreet = true WHERE case_id = ?', [$this->case]));
        expect(noxMark($this->row->id, 'sending'))->toBe('SQLSTATE 55000');
    });

    it('goes in only in the form and on the channels the case allows', function () {
        $insert = fn (string $channel, string $template) => noxOwner(fn () => DB::insert(
            "INSERT INTO messaging.notification_outbox (case_id, channel, template, locale, events, queued_at, last_event_at, available_at)
             VALUES (?, ?, ?, 'om', '{t9}', now(), now(), now() + interval '15 minutes')",
            [$this->case, $channel, $template],
        ));

        expect($insert('sms', NOX_GENERIC))->toBe('SQLSTATE 55000')
            ->and($insert('push', NOX_DISCREET))->toBe('SQLSTATE 55000')
            ->and($insert('push', NOX_GENERIC))->toBe('SQLSTATE 23505');

        expect(noxOwner(fn () => DB::insert(
            "INSERT INTO messaging.notification_outbox (case_id, channel, template, locale, events, queued_at, last_event_at, available_at)
             VALUES (?, 'push', ?, 'om', '{t9}', now(), now(), now() + interval '14 minutes 59 seconds')",
            [$this->case, NOX_GENERIC],
        )))->toBe('SQLSTATE 23514')
            ->and(noxOwner(fn () => DB::insert(
                "INSERT INTO messaging.notification_outbox (case_id, channel, template, locale, events, queued_at, last_event_at, available_at)
                 VALUES (?, 'push', ?, 'om', '{t2}', now(), now(), now() + interval '15 minutes')",
                [$this->case, NOX_GENERIC],
            )))->toBe('SQLSTATE 23514');
    });

    it('refuses a row that breaks the table rules, even from the owner', function (string $template, string $locale, string $events, string $lastEvent) {
        expect(noxOwner(fn () => DB::insert(
            "INSERT INTO messaging.notification_outbox (case_id, channel, template, locale, events, queued_at, last_event_at, available_at)
             VALUES (?, 'push', ?, ?, ?::text[], now(), now() + ?::interval, now() + interval '15 minutes')",
            [$this->case, $template, $locale, $events, $lastEvent],
        )))->toBe('SQLSTATE 23514');
    })->with([
        'unknown template' => ['citizen.notice.other', 'om', '{t9}', '0 minutes'],
        'unknown locale' => [NOX_GENERIC, 'fr', '{t9}', '0 minutes'],
        'no events' => [NOX_GENERIC, 'om', '{}', '0 minutes'],
        'last event before queued' => [NOX_GENERIC, 'om', '{t9}', '-1 minute'],
    ]);

    it('starts queued, even from the owner', function () {
        expect(noxOwner(fn () => DB::insert(
            "INSERT INTO messaging.notification_outbox (case_id, channel, template, locale, events, queued_at, last_event_at, available_at, status, status_changed_at)
             VALUES (?, 'push', ?, 'om', '{t9}', now(), now(), now() + interval '15 minutes', 'sent', now())",
            [$this->case, NOX_GENERIC],
        )))->toBe('SQLSTATE 55000');
    });
});

describe('access', function () {
    it('lets the worker read both tables, and nobody write them', function () {
        noxSet($this->case, $this->proof, push: true);
        noxQueue($this->case, 't9', '2026-12-14 10:00');

        expect(noxAs('gms_worker', null, fn () => DB::scalar('SELECT count(*) FROM messaging.notification_outbox')))->toBe(1)
            ->and(noxAs('gms_worker', null, fn () => DB::scalar('SELECT count(*) FROM messaging.notice_preferences')))->toBe(1)
            ->and(noxAs('gms_worker', null, fn () => DB::update("UPDATE messaging.notification_outbox SET status = 'cancelled'")))->toBe('SQLSTATE 42501')
            ->and(noxAs('gms_worker', null, fn () => DB::scalar("SELECT messaging.queue_notice(?::uuid, 't9', now())", [$this->case])))->toBe('SQLSTATE 42501');

        foreach (['gms_staff', 'gms_citizen', 'gms_report'] as $role) {
            expect(noxAs($role, null, fn () => DB::scalar('SELECT count(*) FROM messaging.notification_outbox')))->toBe('SQLSTATE 42501')
                ->and(noxAs($role, null, fn () => DB::scalar('SELECT count(*) FROM messaging.notice_preferences')))->toBe('SQLSTATE 42501');
        }
    });

    it('gives the citizen functions to the citizen role only', function () {
        foreach (['gms_staff', 'gms_worker', 'gms_report'] as $role) {
            expect(noxAs($role, null, fn () => DB::select('SELECT * FROM citizen.notice_preferences(?::uuid, ?)', [$this->case, $this->proof])))
                ->toBe('SQLSTATE 42501')
                ->and(noxAs($role, null, fn () => DB::select(
                    'SELECT * FROM citizen.set_notice_preferences(?::uuid, ?, NULL, NULL, true, NULL)', [$this->case, $this->proof],
                )))->toBe('SQLSTATE 42501');
        }
    });
});

it('rolls back and reapplies its migration', function () {
    $migration = require database_path('migrations/2026_12_10_003300_create_notification_outbox.php');

    $migration->down();
    DB::statement('RESET ROLE');
    expect(DB::scalar("SELECT to_regclass('messaging.notification_outbox')"))->toBeNull()
        ->and(DB::scalar("SELECT to_regclass('messaging.notice_preferences')"))->toBeNull()
        ->and(DB::scalar("SELECT count(*) FROM pg_trigger WHERE tgname LIKE 'messaging_notice%'"))->toBe(0);

    $migration->up();
    DB::statement('RESET ROLE');
    noxSet($this->case, $this->proof, push: true);
    noxQueue($this->case, 't9', '2026-12-14 10:00');
    expect(noxRows($this->case))->toHaveCount(1);
});
