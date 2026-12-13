<?php

use App\Actions\Intake\RegisterCase;
use App\Domain\Intake\Submission;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The notification outbox and the citizen's notice choices (issue #141;
| notifications.md §3, §4, §7). Synthetic data only; every test is rolled
| back. The rows hold no text and no contact.
*/

/** Run as $role (with $staffId for staff) and keep what it did; 'SQLSTATE …' when refused. */
function nobAs(string $role, ?string $staffId, Closure $callback): mixed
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

/** As the owner, in its own savepoint; 'SQLSTATE …' when refused. */
function nobOwner(Closure $callback): mixed
{
    return nobAs('gms_owner', null, $callback);
}

/** @param  list<string>  $channels */
function nobSet(array $channels, ?bool $discreet = null, ?string $proof = null): mixed
{
    $list = '{'.implode(',', $channels).'}';

    return nobAs('gms_citizen', null, fn () => DB::select(
        'SELECT citizen.set_notice_preferences(?::uuid, ?, ?::text[], ?)',
        [test()->case, $proof ?? test()->proof, $list, $discreet],
    ));
}

function nobPrefs(?string $proof = null): mixed
{
    return nobAs('gms_citizen', null, fn () => DB::selectOne(
        'SELECT array_to_json(channels) AS channels, discreet, array_to_json(available) AS available FROM citizen.notice_preferences(?::uuid, ?)',
        [test()->case, $proof ?? test()->proof],
    ));
}

/** A sealed contact for the case, as confidential filing stores it (synthetic ciphertext). */
function nobContact(string $channel): void
{
    DB::insert(
        "INSERT INTO identity.vault_contacts (case_id, channel, contact_enc, key_id, wrapped_dek) VALUES (?, ?, 'v1.c3ludGhldGlj.bm9uY2U.dGFn', 'contact-kek', 'synthetic-dek')",
        [test()->case, $channel],
    );
}

/** Move the case as staff would, through the guard's flag. */
function nobForce(array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [...array_values($columns), test()->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** @return list<object> the case's notices, oldest first */
function nobNotices(): array
{
    return DB::select(
        "SELECT id, channel, template_key, locale, array_to_string(events, ',') AS events, status, created_at, available_at
         FROM messaging.notification_outbox WHERE case_id = ? ORDER BY created_at, channel",
        [test()->case],
    );
}

function nobQueue(string $event): mixed
{
    return nobOwner(fn () => DB::scalar('SELECT messaging.queue_notice(?::uuid, ?)', [test()->case, $event]));
}

/** A notice that already exists, as the sender would have left it. */
function nobPrior(string $channel, string $status, string $createdAt, string $availableAt): string
{
    return (string) DB::scalar(
        "INSERT INTO messaging.notification_outbox (case_id, channel, template_key, locale, events, status, created_at, available_at)
         VALUES (?, ?, 'citizen.notice.generic', 'om', '{t3}', ?, {$createdAt}, {$availableAt}) RETURNING id",
        [test()->case, $channel, $status],
    );
}

beforeEach(function () {
    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a delayed permit.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;
});

describe('preferences', function () {
    it('starts with every external channel off, and push available', function () {
        $prefs = nobPrefs();

        expect(json_decode($prefs->channels))->toBe([])
            ->and($prefs->discreet)->toBeFalse()
            ->and(json_decode($prefs->available))->toBe(['push'])
            ->and(nobPrefs('not-a-proof'))->toBe('SQLSTATE P0002');
    });

    it('offers SMS and email only with a sealed contact for them', function () {
        expect(nobSet(['sms']))->toBe('SQLSTATE 22023')
            ->and(nobSet(['email', 'push']))->toBe('SQLSTATE 22023');

        nobContact('sms');

        expect(json_decode(nobPrefs()->available))->toBe(['sms', 'push'])
            ->and(nobSet(['push', 'sms', 'push']))->toBeArray()
            ->and(json_decode(nobPrefs()->channels))->toBe(['push', 'sms']);
    });

    it('does not count another case\'s contact', function () {
        $other = test()->case('GMS-2019-000778', null);
        DB::insert(
            "INSERT INTO identity.vault_contacts (case_id, channel, contact_enc, key_id, wrapped_dek) VALUES (?, 'sms', 'v1.c3ludGhldGlj.bm9uY2U.dGFn', 'contact-kek', 'synthetic-dek')",
            [$other],
        );

        expect(nobSet(['sms']))->toBe('SQLSTATE 22023')
            ->and(json_decode(nobPrefs()->available))->toBe(['push']);
    });

    it('holds only sms, email and push, even written directly', function () {
        expect(nobOwner(fn () => DB::insert(
            "INSERT INTO messaging.notice_preferences (case_id, channels, discreet) VALUES (?, '{telegram}', false)", [test()->case],
        )))->toBe('SQLSTATE 23514');
    });

    it('takes only sms, email and push', function (string $channels) {
        expect(nobAs('gms_citizen', null, fn () => DB::select(
            "SELECT citizen.set_notice_preferences(?::uuid, ?, {$channels}, NULL)", [test()->case, test()->proof],
        )))->toBe('SQLSTATE 22023');
    })->with([
        'telegram' => ["'{telegram}'::text[]"],
        'a null channel' => ["ARRAY['push', NULL]::text[]"],
        'no list' => ['NULL::text[]'],
    ]);

    it('lets the citizen choose no channel at all', function () {
        nobSet(['push']);
        nobSet([]);

        expect(json_decode(nobPrefs()->channels))->toBe([])
            ->and(nobQueue('message'))->toBe(0);
    });

    it('starts discreet for sensitive and sea_sh cases, and keeps the last choice', function (string $sensitivity, bool $discreet) {
        DB::update('UPDATE cases.cases SET sensitivity = ? WHERE id = ?', [$sensitivity, test()->case]);

        expect(nobPrefs()->discreet)->toBe($discreet);
        nobSet(['push']);
        expect(nobPrefs()->discreet)->toBe($discreet);
        nobSet(['push'], ! $discreet);
        nobSet(['push']);
        expect(nobPrefs()->discreet)->toBe(! $discreet);
    })->with([
        'normal' => ['normal', false],
        'sensitive' => ['sensitive', true],
        'sea_sh' => ['sea_sh', true],
    ]);

    it('keeps the default while the citizen has not chosen, so it follows the case', function () {
        nobSet(['push']);
        DB::update("UPDATE cases.cases SET sensitivity = 'sea_sh' WHERE id = ?", [test()->case]);

        expect(nobPrefs()->discreet)->toBeTrue()
            ->and(DB::scalar('SELECT discreet FROM messaging.notice_preferences WHERE case_id = ?', [test()->case]))->toBeNull();

        nobSet(['push']);
        $event = DB::selectOne("SELECT data FROM audit.events WHERE case_id = ? AND action = 'notice.preferences_changed' ORDER BY id DESC LIMIT 1", [test()->case]);
        expect(json_decode($event->data, true))->toBe(['channels' => ['push'], 'discreet' => true, 'discreet_by_default' => true]);
    });

    it('refuses a wrong proof', function () {
        expect(nobSet(['push'], proof: 'not-a-proof'))->toBe('SQLSTATE P0002')
            ->and(DB::scalar('SELECT count(*) FROM messaging.notice_preferences'))->toBe(0);
    });

    it('audits a change with the channels and the mode, never a contact', function () {
        nobContact('sms');
        nobSet(['sms', 'push'], true);

        $event = DB::selectOne("SELECT actor_kind, actor_ref, data, source_ip FROM audit.events WHERE case_id = ? AND action = 'notice.preferences_changed'", [test()->case]);
        expect($event->actor_kind)->toBe('citizen')
            ->and($event->actor_ref)->toBeNull()
            ->and($event->source_ip)->toBeNull()
            ->and(json_decode($event->data, true))->toBe(['channels' => ['push', 'sms'], 'discreet' => true, 'discreet_by_default' => false]);
    });
});

describe('queueing', function () {
    it('sends nothing until the citizen chooses a channel', function () {
        nobForce(['state' => 'triage']);
        nobForce(['state' => 'assigned', 'lead_office_id' => '00000000-0000-7000-8000-0000000005a1']);

        expect(nobNotices())->toBe([]);
    });

    it('queues one notice per chosen channel, with no text', function () {
        nobContact('sms');
        nobSet(['sms', 'push']);
        nobForce(['state' => 'triage']);
        nobForce(['state' => 'assigned', 'lead_office_id' => '00000000-0000-7000-8000-0000000005a1']);

        $notices = nobNotices();
        expect(array_map(fn (object $n): array => [$n->channel, $n->template_key, $n->locale, $n->events, $n->status], $notices))->toBe([
            ['push', 'citizen.notice.generic', 'om', 't3', 'queued'],
            ['sms', 'citizen.notice.generic', 'om', 't3', 'queued'],
        ])->and(array_keys((array) DB::selectOne('SELECT * FROM messaging.notification_outbox LIMIT 1')))->toBe([
            'id', 'case_id', 'channel', 'template_key', 'locale', 'events', 'status', 'created_at', 'available_at', 'claimed_at',
        ]);

        foreach ($notices as $notice) {
            expect($notice->available_at)->toBe(DB::scalar('SELECT messaging.notice_time(?, ?::timestamptz)::text', [$notice->channel, $notice->created_at]));
        }
    });

    it('uses the discreet template in discreet mode', function () {
        nobSet(['push'], true);
        nobQueue('message');

        expect(nobNotices()[0]->template_key)->toBe('citizen.notice.discreet');
    });

    it('takes the case locale, or Amharic without one', function () {
        nobSet(['push']);
        DB::update('UPDATE cases.cases SET locale = NULL WHERE id = ?', [test()->case]);
        nobQueue('message');

        expect(nobNotices()[0]->locale)->toBe('am');
    });

    it('sends nothing for a tombstoned case', function () {
        nobSet(['push']);
        nobForce(['state' => 'closed', 'closure_reason' => 'withdrawn', 'closed_at' => now()]);
        DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
            woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [test()->case]);

        expect(nobQueue('message'))->toBe(0)
            ->and(nobNotices())->toBe([]);
    });

    it('merges events within 15 minutes into one notice', function () {
        nobSet(['push']);
        foreach (['t3', 'message', 'message', 't7'] as $event) {
            nobQueue($event);
        }

        expect(array_map(fn (object $n): string => $n->events, nobNotices()))->toBe(['t3,message,t7']);
    });

    it('merges into a notice made 14 minutes ago', function () {
        nobSet(['push']);
        nobPrior('push', 'sent', "clock_timestamp() - interval '14 minutes'", "clock_timestamp() - interval '14 minutes'");
        nobQueue('message');

        expect(array_map(fn (object $n): string => $n->events, nobNotices()))->toBe(['t3,message']);
    });

    it('makes a new notice after 15 minutes', function () {
        nobSet(['push']);
        nobPrior('push', 'sent', "clock_timestamp() - interval '16 minutes'", "clock_timestamp() - interval '16 minutes'");
        nobQueue('message');

        expect(array_map(fn (object $n): string => $n->events, nobNotices()))->toBe(['t3', 'message']);
    });

    it('adds events to a notice still waiting to go', function () {
        nobSet(['push']);
        nobPrior('push', 'queued', "clock_timestamp() - interval '1 hour'", "clock_timestamp() + interval '5 hours'");
        nobQueue('message');

        expect(array_map(fn (object $n): string => $n->events, nobNotices()))->toBe(['t3,message']);
    });

    it('adds events to a notice that is due but still queued, as one held by a shutdown (#741)', function () {
        nobSet(['push']);
        nobPrior('push', 'queued', "clock_timestamp() - interval '3 hours'", "clock_timestamp() - interval '3 hours'");
        nobQueue('message');
        nobQueue('t7');

        expect(array_map(fn (object $n): string => $n->events, nobNotices()))->toBe(['t3,message,t7']);
    });

    it('ignores cancelled notices when merging', function () {
        nobSet(['push']);
        nobPrior('push', 'cancelled', 'clock_timestamp()', 'clock_timestamp()');
        nobQueue('message');

        expect(array_map(fn (object $n): array => [$n->events, $n->status], nobNotices()))->toBe([['t3', 'cancelled'], ['message', 'queued']]);
    });

    it('holds the fourth notice of a local day until 07:00 the next day', function () {
        nobSet(['push']);
        $today = "(sla.local_day(clock_timestamp()) + time '00:00') AT TIME ZONE 'Africa/Addis_Ababa'";
        nobPrior('push', 'sent', "{$today} - interval '1 day'", $today);
        nobPrior('push', 'failed', "{$today} - interval '1 day'", $today);
        nobPrior('push', 'cancelled', "{$today} - interval '1 day'", $today);
        nobPrior('push', 'sent', "{$today} - interval '1 day'", $today);
        nobQueue('message');

        $next = "((sla.local_day(clock_timestamp()) + 1) + time '07:00') AT TIME ZONE 'Africa/Addis_Ababa'";
        expect(DB::scalar("SELECT available_at = {$next} FROM messaging.notification_outbox WHERE case_id = ? AND events = '{message}'", [test()->case]))
            ->toBeTrue();
    });

    it('sends the third notice of a local day at once', function () {
        nobSet(['push']);
        $today = "(sla.local_day(clock_timestamp()) + time '00:00') AT TIME ZONE 'Africa/Addis_Ababa'";
        nobPrior('push', 'sent', "{$today} - interval '1 day'", $today);
        nobPrior('push', 'failed', "{$today} - interval '1 day'", $today);
        nobPrior('push', 'cancelled', "{$today} - interval '1 day'", $today);
        nobQueue('message');

        expect(DB::scalar("SELECT available_at = created_at FROM messaging.notification_outbox WHERE case_id = ? AND events = '{message}'", [test()->case]))
            ->toBeTrue();
    });

    it('holds SMS between 21:00 and 07:00 local, and nothing else', function (string $channel, string $at, string $expected) {
        expect(DB::scalar("SELECT to_char(messaging.notice_time(?, ?::timestamptz) AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI')", [$channel, $at]))
            ->toBe($expected);
    })->with([
        'sms in the day' => ['sms', '2026-12-10 12:00+03', '2026-12-10 12:00'],
        'sms at 07:00' => ['sms', '2026-12-10 07:00+03', '2026-12-10 07:00'],
        'sms at 20:59' => ['sms', '2026-12-10 20:59+03', '2026-12-10 20:59'],
        'sms at 21:00' => ['sms', '2026-12-10 21:00+03', '2026-12-11 07:00'],
        'sms before midnight' => ['sms', '2026-12-10 23:30+03', '2026-12-11 07:00'],
        'sms after midnight' => ['sms', '2026-12-11 02:00+03', '2026-12-11 07:00'],
        'sms at 06:59' => ['sms', '2026-12-11 06:59+03', '2026-12-11 07:00'],
        'push at night' => ['push', '2026-12-10 23:30+03', '2026-12-10 23:30'],
        'email at night' => ['email', '2026-12-11 02:00+03', '2026-12-11 02:00'],
    ]);
});

describe('events', function () {
    beforeEach(function () {
        nobSet(['push']);
    });

    it('sends a notice for the events in notifications.md §4, and none for the others', function (array $from, array $to, ?string $event) {
        if (($to['primary_case_id'] ?? null) === 'another case') {
            $to['primary_case_id'] = test()->case('GMS-2019-000777', null);
        }
        nobForce($from);
        DB::update("UPDATE messaging.notification_outbox SET status = 'cancelled' WHERE case_id = ?", [test()->case]);
        $before = count(nobNotices());
        nobForce($to);

        $notices = array_slice(nobNotices(), $before);
        expect(array_map(fn (object $n): string => $n->events, $notices))->toBe($event === null ? [] : [$event]);
    })->with([
        'T2 start triage' => [['state' => 'registered'], ['state' => 'triage'], null],
        'T3 route' => [['state' => 'triage'], ['state' => 'assigned'], 't3'],
        'T4 redirected' => [['state' => 'triage'], ['state' => 'closed', 'closure_reason' => 'redirected', 'closed_at' => now()], 't4'],
        'T4 not accepted' => [['state' => 'registered'], ['state' => 'closed', 'closure_reason' => 'not_accepted', 'closed_at' => now()], 't4'],
        'T5 accept' => [['state' => 'assigned'], ['state' => 'investigation'], null],
        'T6 transfer' => [['state' => 'investigation'], ['state' => 'assigned', 'transfer_count' => 1], 't6'],
        'T6 transfer from assigned' => [['state' => 'assigned'], ['transfer_count' => 1], 't6'],
        'T7 request' => [['state' => 'investigation'], ['state' => 'awaiting_citizen'], 't7'],
        'T8 cancel' => [['state' => 'awaiting_citizen'], ['state' => 'investigation'], 't8'],
        'T9 hold' => [['state' => 'investigation'], ['state' => 'on_hold'], 't9'],
        'T10 resume' => [['state' => 'on_hold'], ['state' => 'investigation'], 't10'],
        'T11 propose' => [['state' => 'investigation'], ['state' => 'pending_approval'], null],
        'T12 approve' => [['state' => 'pending_approval'], ['state' => 'resolved'], 't12'],
        'T13 return' => [['state' => 'pending_approval'], ['state' => 'investigation'], null],
        'T14 appeal' => [['state' => 'resolved'], ['state' => 'appeal'], 't14'],
        'T15 close after rating' => [['state' => 'resolved'], ['state' => 'closed', 'closure_reason' => 'resolved', 'closed_at' => now()], null],
        'T16 appeal after closure' => [['state' => 'closed', 'closure_reason' => 'redirected', 'closed_at' => now()], ['state' => 'appeal', 'closure_reason' => null, 'closed_at' => null], 't16'],
        'T17 uphold' => [['state' => 'appeal'], ['state' => 'assigned'], 't17'],
        'T18 dismiss' => [['state' => 'appeal'], ['state' => 'closed', 'closure_reason' => 'appeal_dismissed', 'closed_at' => now()], 't18'],
        'T19 withdraw' => [['state' => 'investigation'], ['state' => 'closed', 'closure_reason' => 'withdrawn', 'closed_at' => now()], null],
        'T20 no response' => [['state' => 'awaiting_citizen'], ['state' => 'closed', 'closure_reason' => 'no_response', 'closed_at' => now()], 't20'],
        'T21 merge' => [['state' => 'investigation'], ['state' => 'closed', 'closure_reason' => 'merged', 'closed_at' => now(), 'primary_case_id' => 'another case'], 't21'],
        'T22 reopen' => [['state' => 'closed', 'closure_reason' => 'resolved', 'closed_at' => now()], ['state' => 'investigation', 'closure_reason' => null, 'closed_at' => null], 't22'],
        'no change' => [['state' => 'investigation'], ['state' => 'investigation'], null],
        'no change while awaiting' => [['state' => 'awaiting_citizen'], ['state' => 'awaiting_citizen'], null],
        'no change on hold' => [['state' => 'on_hold'], ['state' => 'on_hold'], null],
        'no change when closed' => [['state' => 'closed', 'closure_reason' => 'resolved', 'closed_at' => now()], ['state' => 'closed'], null],
    ]);

    it('sends a notice for a staff message, not for the citizen\'s own', function () {
        $officer = test()->staff('Officer Nob');
        nobOwner(fn () => DB::scalar(
            "SELECT messaging.append(c, 'citizen', NULL, NULL, 'Synthetic: a question.', 'en', NULL) FROM cases.cases c WHERE c.id = ?", [test()->case],
        ));
        expect(nobNotices())->toBe([]);

        nobOwner(fn () => DB::scalar(
            "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', 'Synthetic: a reply.', 'en', NULL) FROM cases.cases c WHERE c.id = ?", [$officer, test()->case],
        ));
        expect(array_map(fn (object $n): string => $n->events, nobNotices()))->toBe(['message']);
    });

    it('sends nothing for the citizen\'s own answer, and one notice for the officer cancelling', function () {
        $granter = test()->staff('Granter Nob');
        $approver = test()->staff('Approver Nob');
        $officer = test()->staff('Officer Nob');
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'case_officer', 'region', ?, ?)",
            [$officer, $granter, $approver],
        );
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$officer]);
        nobForce(['state' => 'investigation']);

        $ask = fn () => nobAs('gms_staff', $officer, fn () => DB::scalar(
            "SELECT messaging.request_information(?::uuid, 'Synthetic: the permit number?', 'en', NULL)", [test()->case],
        ));

        // T7 and its question are one notice.
        $ask();
        expect(array_map(fn (object $n): string => $n->events, nobNotices()))->toBe(['t7,message']);

        // The answer adds nothing, even to a notice made long before.
        DB::update("UPDATE messaging.notification_outbox SET status = 'cancelled' WHERE case_id = ?", [test()->case]);
        nobAs('gms_citizen', null, fn () => DB::scalar(
            "SELECT citizen.provide_information(?::uuid, ?, 'Synthetic: 0000.', 'en')", [test()->case, test()->proof],
        ));
        expect(array_map(fn (object $n): string => $n->status, nobNotices()))->toBe(['cancelled']);

        // The officer cancelling a later request is a notice.
        $ask();
        DB::update("UPDATE messaging.notification_outbox SET status = 'cancelled' WHERE case_id = ? AND status = 'queued'", [test()->case]);
        nobAs('gms_staff', $officer, fn () => DB::scalar(
            "SELECT cases.staff_transition(?::uuid, 'cancel_request', 'case_officer')", [test()->case],
        ));
        expect(DB::scalar("SELECT array_to_string(events, ',') FROM messaging.notification_outbox WHERE case_id = ? AND status = 'queued'", [test()->case]))->toBe('t8');
    });

    it('is written in the same transaction as its cause', function () {
        DB::beginTransaction();
        nobForce(['state' => 'triage']);
        nobForce(['state' => 'assigned']);
        expect(nobNotices())->toHaveCount(1);
        DB::rollBack();

        expect(nobNotices())->toBe([]);
    });
});

describe('cancelling', function () {
    it('cancels the queued notices of a channel turned off', function () {
        nobContact('sms');
        nobSet(['sms', 'push']);
        nobQueue('message');
        nobSet(['sms']);

        expect(array_map(fn (object $n): array => [$n->channel, $n->status], nobNotices()))->toBe([['push', 'cancelled'], ['sms', 'queued']]);
    });

    it('cancels the queued generic notices when discreet mode goes on, and sends discreet ones after', function () {
        nobContact('sms');
        nobSet(['sms', 'push']);
        nobQueue('message');
        $sent = nobPrior('push', 'sent', "clock_timestamp() - interval '1 hour'", "clock_timestamp() - interval '1 hour'");
        nobSet(['sms', 'push'], true);

        expect(array_map(fn (object $n): array => [$n->channel, $n->template_key, $n->status], nobNotices()))->toBe([
            ['push', 'citizen.notice.generic', 'sent'],
            ['push', 'citizen.notice.generic', 'cancelled'],
            ['sms', 'citizen.notice.generic', 'cancelled'],
        ]);

        nobQueue('t9');
        expect(array_map(fn (object $n): string => $n->template_key, array_slice(nobNotices(), 3)))
            ->toBe(['citizen.notice.discreet', 'citizen.notice.discreet']);
    });

    it('cancels the queued generic notices when the case becomes sensitive while discreet is the default', function (string $sensitivity) {
        nobSet(['push']);
        nobQueue('message');
        DB::update('UPDATE cases.cases SET sensitivity = ? WHERE id = ?', [$sensitivity, test()->case]);

        expect(nobNotices()[0]->status)->toBe('cancelled');
        nobQueue('t9');
        expect(nobNotices()[1]->template_key)->toBe('citizen.notice.discreet');
    })->with(['sensitive', 'sea_sh']);

    it('keeps the queued discreet notices when the case becomes sensitive', function () {
        nobSet(['push'], true);
        nobQueue('message');
        DB::update("UPDATE cases.cases SET sensitivity = 'sea_sh' WHERE id = ?", [test()->case]);

        expect(array_map(fn (object $n): array => [$n->template_key, $n->status], nobNotices()))->toBe([['citizen.notice.discreet', 'queued']]);
    });

    it('keeps the generic notices when the citizen chose discreet mode off, or the case stays not sensitive', function (?bool $discreet, string $sensitivity) {
        nobSet(['push'], $discreet);
        nobQueue('message');
        DB::update('UPDATE cases.cases SET sensitivity = ? WHERE id = ?', [$sensitivity, test()->case]);
        nobQueue('t9');

        expect(array_map(fn (object $n): array => [$n->template_key, $n->status], nobNotices()))->toBe([['citizen.notice.generic', 'queued']]);
    })->with([
        'chosen off, now sea_sh' => [false, 'sea_sh'],
        'default, still normal' => [null, 'senior_official'],
    ]);

    it('keeps the queued notices when nothing they need changes', function () {
        nobSet(['push']);
        nobQueue('message');
        nobSet(['push'], false);

        expect(nobNotices()[0]->status)->toBe('queued');
    });
});

describe('the outbox rows', function () {
    it('are never deleted, and only gain events and move their status forward', function () {
        nobSet(['push']);
        nobQueue('message');
        $id = nobNotices()[0]->id;
        $update = fn (string $set) => nobOwner(fn () => DB::update("UPDATE messaging.notification_outbox SET {$set} WHERE id = ?", [$id]));

        expect(nobOwner(fn () => DB::delete('DELETE FROM messaging.notification_outbox WHERE id = ?', [$id])))->toBe('SQLSTATE 55000')
            ->and($update("template_key = 'citizen.notice.discreet'"))->toBe('SQLSTATE 55000')
            ->and($update("locale = 'en'"))->toBe('SQLSTATE 55000')
            ->and($update("channel = 'sms'"))->toBe('SQLSTATE 55000')
            ->and($update("available_at = available_at + interval '1 hour'"))->toBe('SQLSTATE 55000')
            ->and($update("created_at = created_at - interval '1 hour'"))->toBe('SQLSTATE 55000')
            ->and($update("events = '{t3}'"))->toBe('SQLSTATE 55000')
            ->and($update("events = '{message,t3}'"))->toBe(1)
            ->and($update("status = 'sent'"))->toBe('SQLSTATE 55000')
            ->and($update("status = 'failed'"))->toBe('SQLSTATE 55000')
            ->and($update("status = 'sending'"))->toBe(1)
            ->and($update("status = 'cancelled'"))->toBe('SQLSTATE 55000')
            ->and($update("status = 'queued'"))->toBe(1)
            ->and($update("status = 'sending'"))->toBe(1)
            ->and($update("status = 'sent'"))->toBe(1)
            ->and($update("status = 'queued'"))->toBe('SQLSTATE 55000')
            ->and($update("events = '{message,t3,t7}'"))->toBe(1);
    });

    it('are claimed only while their channel is chosen and their form matches discreet mode', function () {
        nobSet(['push']);
        nobQueue('message');
        $id = nobNotices()[0]->id;
        $claim = fn () => nobOwner(fn () => DB::update("UPDATE messaging.notification_outbox SET status = 'sending' WHERE id = ?", [$id]));
        $prefs = fn (string $set) => nobOwner(fn () => DB::update("UPDATE messaging.notice_preferences SET {$set} WHERE case_id = ?", [test()->case]));

        $prefs("channels = '{}'");
        expect($claim())->toBe('SQLSTATE 55000');
        $prefs("channels = '{push}', discreet = true");
        expect($claim())->toBe('SQLSTATE 55000');
        $prefs('discreet = false');
        expect($claim())->toBe(1);
    });

    it('are claimed in discreet form only while discreet mode is on', function () {
        nobSet(['push'], true);
        nobQueue('message');
        $id = nobNotices()[0]->id;
        nobOwner(fn () => DB::update('UPDATE messaging.notice_preferences SET discreet = false WHERE case_id = ?', [test()->case]));

        expect(nobOwner(fn () => DB::update("UPDATE messaging.notification_outbox SET status = 'sending' WHERE id = ?", [$id])))->toBe('SQLSTATE 55000');
    });

    it('are never available before they are made', function () {
        expect(nobOwner(fn () => nobPrior('push', 'queued', 'clock_timestamp()', "clock_timestamp() - interval '1 second'")))->toBe('SQLSTATE 23514');
    });

    it('end in failed or cancelled for good', function () {
        nobSet(['push']);
        nobQueue('message');
        nobPrior('push', 'queued', "clock_timestamp() - interval '1 hour'", "clock_timestamp() + interval '1 hour'");
        [$first, $second] = array_map(fn (object $n): string => $n->id, nobNotices());
        $update = fn (string $id, string $set) => nobOwner(fn () => DB::update("UPDATE messaging.notification_outbox SET {$set} WHERE id = ?", [$id]));

        $update($first, "status = 'sending'");
        $update($first, "status = 'failed'");
        $update($second, "status = 'cancelled'");

        expect($update($first, "status = 'queued'"))->toBe('SQLSTATE 55000')
            ->and($update($first, "status = 'sending'"))->toBe('SQLSTATE 55000')
            ->and($update($second, "status = 'queued'"))->toBe('SQLSTATE 55000')
            ->and($update($second, "events = '{t3,message}'"))->toBe('SQLSTATE 55000');
    });

    it('are not readable or writable by any runtime role, nor are the choices', function () {
        nobSet(['push']);
        nobQueue('message');

        foreach (['gms_citizen', 'gms_staff', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
            expect($this->isDenied(fn () => $this->asRole($role, null, fn () => DB::select('SELECT * FROM messaging.notification_outbox'))))->toBeTrue($role)
                ->and($this->isDenied(fn () => $this->asRole($role, null, fn () => DB::select('SELECT * FROM messaging.notice_preferences'))))->toBeTrue($role)
                ->and(DB::scalar("SELECT has_function_privilege(?, 'messaging.queue_notice(uuid, text)', 'EXECUTE')", [$role]))->toBeFalse($role);
        }

        expect(DB::scalar("SELECT has_function_privilege('gms_staff', 'citizen.set_notice_preferences(uuid, text, text[], boolean)', 'EXECUTE')"))->toBeFalse()
            ->and(DB::scalar("SELECT has_function_privilege('gms_staff', 'citizen.notice_preferences(uuid, text)', 'EXECUTE')"))->toBeFalse();
    });
});
