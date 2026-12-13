<?php

use App\Actions\Intake\RegisterCase;
use App\Domain\Intake\Submission;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The notice sender in the database (issue #146; notifications.md §7;
| data-model.md §5.4, §11 tests 13-14; threat model §6.7). Synthetic data
| only; every test is rolled back. No text and no contact in clear.
*/

/** Run as $role and keep what it did; 'SQLSTATE …' when refused. */
function nsdAs(string $role, Closure $callback): mixed
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.$role);
        $result = $callback();
        DB::statement('RESET ROLE');
        DB::commit();

        return $result;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'SQLSTATE '.$e->getCode();
    }
}

/** @return list<object>|string the claimed notices, as the worker */
function nsdClaim(?int $limit = 10, ?string $channels = '{sms,email,push}'): array|string
{
    return nsdAs('gms_worker', fn () => DB::select(
        'SELECT id, case_id, channel, template_key, locale, notice_tag, attempts FROM messaging.claim_notices(?, ?::text[])',
        [$limit, $channels],
    ));
}

function nsdContact(string $outbox): mixed
{
    return nsdAs('gms_worker', fn () => DB::selectOne(
        'SELECT contact_enc, key_id, wrapped_dek FROM identity.notification_contact(?::uuid)',
        [$outbox],
    ));
}

function nsdAttempt(string $outbox, ?bool $accepted, ?string $error = null, string $provider = 'test_gateway', ?string $ref = 'synthetic-ref-1'): mixed
{
    return nsdAs('gms_worker', fn () => DB::scalar(
        'SELECT messaging.record_attempt(?::uuid, ?, ?, ?, ?)',
        [$outbox, $provider, $accepted, $ref, $error],
    ));
}

/** The case's choices, written as citizen.set_notice_preferences would. */
function nsdPrefs(string $channels, ?bool $discreet = null, ?string $case = null): void
{
    DB::insert(
        'INSERT INTO messaging.notice_preferences (case_id, channels, discreet) VALUES (?, ?::text[], ?)
         ON CONFLICT (case_id) DO UPDATE SET channels = EXCLUDED.channels, discreet = EXCLUDED.discreet',
        [$case ?? test()->case, $channels, $discreet],
    );
}

/** A sealed contact for the case (synthetic ciphertext). */
function nsdVault(string $channel, ?string $case = null): void
{
    DB::insert(
        "INSERT INTO identity.vault_contacts (case_id, channel, contact_enc, key_id, wrapped_dek) VALUES (?, ?, 'v1.c3ludGhldGlj.bm9uY2U.dGFn', 'contact-kek', 'synthetic-dek')",
        [$case ?? test()->case, $channel],
    );
}

/** A notice as the outbox would hold it. */
function nsdNotice(string $channel = 'sms', string $status = 'queued', string $createdAt = 'clock_timestamp()', ?string $availableAt = null, string $template = 'citizen.notice.generic', ?string $claimedAt = null, ?string $case = null): string
{
    $availableAt ??= $createdAt;
    $claimedAt ??= 'NULL';

    return (string) DB::scalar(
        "INSERT INTO messaging.notification_outbox (case_id, channel, template_key, locale, events, status, created_at, available_at, claimed_at)
         VALUES (?, ?, ?, 'om', '{t3}', ?, {$createdAt}, {$availableAt}, {$claimedAt}) RETURNING id",
        [$case ?? test()->case, $channel, $template, $status],
    );
}

function nsdStatus(string $outbox): string
{
    return (string) DB::scalar('SELECT status FROM messaging.notification_outbox WHERE id = ?', [$outbox]);
}

function nsdNewCase(): string
{
    return app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic second complaint about a road.', descriptionLanguage: 'en',
    ), '583921')->caseId;
}

/**
 * A declared shutdown of $kind from $from, ended at $to when given (SQL
 * expressions, each read once so the grant's five minutes hold).
 */
function nsdShutdown(string $kind, string $from, ?string $to = null): string
{
    $head = test()->staff('Head Nsd '.bin2hex(random_bytes(3)));
    $from = DB::getPdo()->quote((string) DB::scalar("SELECT ({$from})::text"));
    $id = (string) DB::scalar(
        "WITH g AS (INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at)
                    VALUES (?, 'sla.shutdown_declare', {$from}, {$from}::timestamptz + interval '5 minutes') RETURNING id)
         INSERT INTO sla.shutdown_declarations (kind, declared_by, declared_at, started_at, reason, public_note_key, declare_step_up_id)
         SELECT ?, ?, {$from}, {$from}, 'Synthetic: the network is off.', 'sla.shutdown.internet', g.id FROM g RETURNING id",
        [$head, $kind, $head],
    );
    if ($to !== null) {
        nsdEndShutdown($id, $to);
    }

    return $id;
}

function nsdEndShutdown(string $id, string $to): void
{
    $head = (string) DB::scalar('SELECT declared_by FROM sla.shutdown_declarations WHERE id = ?', [$id]);
    $to = DB::getPdo()->quote((string) DB::scalar("SELECT ({$to})::text"));
    DB::update(
        "WITH g AS (INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at)
                    VALUES (?, 'sla.shutdown_end', {$to}, {$to}::timestamptz + interval '5 minutes') RETURNING id)
         UPDATE sla.shutdown_declarations SET ended_at = {$to}, ended_by = ?, end_recorded_at = {$to},
                end_reason = 'Synthetic: it is back.', end_step_up_id = (SELECT id FROM g) WHERE id = ?",
        [$head, $head, $id],
    );
}

beforeEach(function () {
    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a delayed permit.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;
    nsdVault('sms');
    nsdPrefs('{sms,push}');
});

describe('claiming', function () {
    it('claims the due notices that may still go, with what the sender needs and nothing more', function () {
        $id = nsdNotice('sms');
        $tag = DB::scalar('SELECT notice_tag FROM cases.cases WHERE id = ?', [test()->case]);

        $claimed = nsdClaim();

        expect($claimed)->toHaveCount(1)
            ->and((array) $claimed[0])->toBe([
                'id' => $id, 'case_id' => test()->case, 'channel' => 'sms', 'template_key' => 'citizen.notice.generic',
                'locale' => 'om', 'notice_tag' => $tag, 'attempts' => 0,
            ])
            ->and(nsdStatus($id))->toBe('sending')
            ->and(DB::scalar('SELECT claimed_at IS NOT NULL FROM messaging.notification_outbox WHERE id = ?', [$id]))->toBeTrue()
            ->and(nsdClaim())->toBe([]);
    });

    it('leaves the notices that are not due yet', function () {
        $later = nsdNotice('sms', availableAt: "clock_timestamp() + interval '1 minute'");

        $notAllowedYet = nsdNotice('email', availableAt: "clock_timestamp() + interval '1 minute'");

        expect(nsdClaim())->toBe([])
            ->and(nsdStatus($later))->toBe('queued')
            ->and(nsdStatus($notAllowedYet))->toBe('queued');
    });

    it('cancels the due notices that are no longer allowed, and those of a tombstoned case', function () {
        $off = nsdNotice('email');
        $form = nsdNotice('push', template: 'citizen.notice.discreet');
        $other = nsdNewCase();
        nsdPrefs('{push}', case: $other);
        $tomb = nsdNotice('push', case: $other);
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'withdrawn', closed_at = now() WHERE id = ?", [$other]);
        DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL, woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$other]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
        $fine = nsdNotice('push');

        expect(array_map(fn (object $n): string => $n->id, nsdClaim()))->toBe([$fine])
            ->and([nsdStatus($off), nsdStatus($form), nsdStatus($tomb)])->toBe(['cancelled', 'cancelled', 'cancelled']);
    });

    it('claims the oldest first, up to the limit', function () {
        $second = nsdNotice('sms', createdAt: "clock_timestamp() - interval '1 minute'");
        $first = nsdNotice('push', createdAt: "clock_timestamp() - interval '2 minutes'");

        expect(array_map(fn (object $n): string => $n->id, nsdClaim(1)))->toBe([$first])
            ->and(array_map(fn (object $n): string => $n->id, nsdClaim(1)))->toBe([$second]);
    });

    it('takes 1 to 500 at a time', function (?int $limit) {
        expect(nsdClaim($limit))->toBe('SQLSTATE 22023');
    })->with([0, 501, null]);

    it('claims only on the channels asked for, and cancels only there', function () {
        $sms = nsdNotice('sms');
        $push = nsdNotice('push');
        $email = nsdNotice('email');

        expect(array_map(fn (object $n): string => $n->id, nsdClaim(channels: '{push}')))->toBe([$push])
            ->and([nsdStatus($sms), nsdStatus($email)])->toBe(['queued', 'queued'])
            ->and(array_map(fn (object $n): string => $n->id, nsdClaim(channels: '{sms,email}')))->toBe([$sms])
            ->and(nsdStatus($email))->toBe('cancelled');
    });

    it('takes sms, email or push only', function (?string $channels) {
        expect(nsdClaim(channels: $channels))->toBe('SQLSTATE 22023');
    })->with([null, '{}', '{telegram}', '{sms,NULL}']);

    it('takes a stale claim back only on the channels asked for', function () {
        $stale = nsdNotice('sms', 'sending', "clock_timestamp() - interval '20 minutes'", claimedAt: "clock_timestamp() - interval '16 minutes'");

        expect(nsdClaim(channels: '{push}'))->toBe([])
            ->and(nsdStatus($stale))->toBe('sending');
    });

    it('takes a claim back after 15 minutes, with the tries so far', function () {
        $stale = nsdNotice('sms', 'sending', "clock_timestamp() - interval '20 minutes'", claimedAt: "clock_timestamp() - interval '16 minutes'");
        $fresh = nsdNotice('push', 'sending', "clock_timestamp() - interval '20 minutes'", claimedAt: "clock_timestamp() - interval '14 minutes'");
        DB::insert("INSERT INTO messaging.delivery_attempts (outbox_id, attempt_no, provider, outcome, error_code) VALUES (?, 1, 'test_gateway', 'failed', 'timeout')", [$stale]);

        $claimed = nsdClaim();

        expect(array_map(fn (object $n): array => [$n->id, $n->attempts], $claimed))->toBe([[$stale, 1]])
            ->and(nsdStatus($fresh))->toBe('sending');
    });
});

describe('the contact path', function () {
    it('gives the sealed contact of a notice being sent, and audits the read without the value', function () {
        $id = nsdNotice('sms');
        nsdClaim();

        $contact = nsdContact($id);
        $event = DB::selectOne("SELECT actor_kind, actor_ref, subject, data, source_ip FROM audit.events WHERE action = 'contact.resolved' AND case_id = ?", [test()->case]);

        expect((array) $contact)->toBe(['contact_enc' => 'v1.c3ludGhldGlj.bm9uY2U.dGFn', 'key_id' => 'contact-kek', 'wrapped_dek' => 'synthetic-dek'])
            ->and($event->actor_kind)->toBe('system')
            ->and($event->actor_ref)->toBeNull()
            ->and($event->source_ip)->toBeNull()
            ->and($event->subject)->toBe('messaging.notification_outbox:'.$id)
            ->and(json_decode($event->data, true))->toBe(['channel' => 'sms'])
            ->and(DB::scalar('SELECT count(*) FROM messaging.contact_reads WHERE outbox_id = ?', [$id]))->toBe(1);
    });

    it('gives each notice its own case\'s contact, never another case\'s (data model §11 rule 13)', function () {
        // Three cases with an sms and an email contact each, all different.
        $cases = [test()->case, nsdNewCase(), nsdNewCase()];
        DB::delete('DELETE FROM identity.vault_contacts WHERE case_id = ?', [test()->case]);
        $notices = [];
        foreach ($cases as $i => $case) {
            nsdPrefs('{sms,email}', case: $case);
            foreach (['sms', 'email'] as $channel) {
                DB::insert(
                    "INSERT INTO identity.vault_contacts (case_id, channel, contact_enc, key_id, wrapped_dek) VALUES (?, ?, ?, 'contact-kek', ?)",
                    [$case, $channel, "v1.{$channel}{$i}.bm9uY2U.dGFn", "synthetic-dek-{$channel}{$i}"],
                );
                $notices[] = [nsdNotice($channel, case: $case), $channel, $i];
            }
        }
        expect(nsdClaim())->toHaveCount(6);

        foreach (array_reverse($notices) as [$id, $channel, $i]) {
            expect((array) nsdContact($id))->toBe(['contact_enc' => "v1.{$channel}{$i}.bm9uY2U.dGFn", 'key_id' => 'contact-kek', 'wrapped_dek' => "synthetic-dek-{$channel}{$i}"]);
        }
        expect(DB::select("SELECT case_id, subject FROM audit.events WHERE action = 'contact.resolved' ORDER BY id"))
            ->toEqual(array_map(fn (array $n): object => (object) ['case_id' => $cases[$n[2]], 'subject' => 'messaging.notification_outbox:'.$n[0]], array_reverse($notices)));
    });

    it('refuses a notice that is not being sent', function (string $status) {
        $id = nsdNotice('sms', $status);

        expect(nsdContact($id))->toBe('SQLSTATE 55000');
    })->with(['queued', 'sent', 'failed', 'cancelled']);

    it('refuses an unknown notice and a push notice', function () {
        $push = nsdNotice('push');
        nsdClaim();

        expect(nsdContact($push))->toBe('SQLSTATE 55000')
            ->and(nsdContact('01890000-0000-7000-8000-000000000000'))->toBe('SQLSTATE 55000');
    });

    it('refuses a notice claimed before the citizen turned its channel off or went discreet', function (string $channels, ?bool $discreet) {
        $id = nsdNotice('sms');
        nsdClaim();
        nsdPrefs($channels, $discreet);

        expect(nsdContact($id))->toBe('SQLSTATE 55000')
            ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'contact.resolved'"))->toBe(0);
    })->with([
        'channel off' => ['{push}', null],
        'discreet on' => ['{sms,push}', true],
    ]);

    it('cancels every queued generic notice and refuses a claimed one when the citizen goes discreet (data model §11 rule 14)', function () {
        $claimed = nsdNotice('sms');
        nsdClaim();
        $queued = [nsdNotice('sms'), nsdNotice('push'), nsdNotice('push', availableAt: "clock_timestamp() + interval '1 hour'")];
        $discreet = nsdNotice('push', template: 'citizen.notice.discreet');
        $other = nsdNotice('sms', case: nsdNewCase());
        $before = DB::scalar('SELECT count(*) FROM messaging.notification_outbox');

        // The switch as the citizen makes it, with the case's proof.
        nsdAs('gms_citizen', fn () => DB::select(
            "SELECT citizen.set_notice_preferences(?::uuid, ?, '{sms,push}'::text[], true)",
            [test()->case, test()->proof],
        ));

        expect(array_map(fn (string $id): string => nsdStatus($id), $queued))->toBe(['cancelled', 'cancelled', 'cancelled'])
            ->and(nsdStatus($discreet))->toBe('queued')
            ->and(nsdStatus($other))->toBe('queued')
            ->and(DB::scalar("SELECT count(*) FROM messaging.notification_outbox WHERE case_id = ? AND status = 'queued' AND template_key <> 'citizen.notice.discreet'", [test()->case]))->toBe(0)
            ->and(DB::scalar('SELECT count(*) FROM messaging.notification_outbox'))->toBe($before)
            ->and(nsdContact($claimed))->toBe('SQLSTATE 55000')
            ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'contact.resolved'"))->toBe(0);
    });

    it('refuses a channel the case has no contact for', function () {
        $id = nsdNotice('email');
        nsdPrefs('{email}');
        nsdClaim();

        expect(nsdContact($id))->toBe('SQLSTATE 55000');
    });

    it('stops after 600 reads in an hour', function (int $recent, int $older, string $expected) {
        $id = nsdNotice('sms');
        nsdClaim();
        DB::insert(
            "INSERT INTO messaging.contact_reads (outbox_id, created_at) SELECT ?, clock_timestamp() - interval '59 minutes' FROM generate_series(1, ?)",
            [$id, $recent],
        );
        DB::insert("INSERT INTO messaging.contact_reads (outbox_id, created_at) SELECT ?, clock_timestamp() - interval '61 minutes' FROM generate_series(1, ?)", [$id, $older]);

        $result = nsdContact($id);

        expect(is_string($result) ? $result : 'read')->toBe($expected);
    })->with([
        '599 in the hour' => [599, 10, 'read'],
        '600 in the hour' => [600, 0, 'SQLSTATE 53400'],
    ]);

    it('is not open to the citizen site or staff', function (string $role) {
        $id = nsdNotice('sms');
        nsdClaim();

        expect(nsdAs($role, fn () => DB::select('SELECT * FROM identity.notification_contact(?::uuid)', [$id])))->toBe('SQLSTATE 42501')
            ->and(nsdAs($role, fn () => DB::select("SELECT * FROM messaging.claim_notices(1, '{sms}')")))->toBe('SQLSTATE 42501')
            ->and(nsdAs($role, fn () => DB::select("SELECT messaging.record_attempt(?::uuid, 'x', true, NULL, NULL)", [$id])))->toBe('SQLSTATE 42501');
    })->with(['gms_citizen', 'gms_staff', 'gms_report']);

    it('never lets the worker read the vault or the sender tables directly', function (string $table) {
        expect(nsdAs('gms_worker', fn () => DB::select("SELECT * FROM {$table} LIMIT 1")))->toBe('SQLSTATE 42501');
    })->with([
        'identity.vault_contacts', 'identity.vault_entries', 'messaging.notification_outbox',
        'messaging.delivery_attempts', 'messaging.contact_reads', 'messaging.notice_preferences',
    ]);
});

describe('tries', function () {
    it('marks an accepted notice sent, keeping the provider reference', function () {
        $id = nsdNotice('sms');
        nsdClaim();

        expect(nsdAttempt($id, true, 'ignored'))->toBe('sent')
            ->and(nsdStatus($id))->toBe('sent')
            ->and((array) DB::selectOne('SELECT attempt_no, provider, provider_message_id, outcome, error_code FROM messaging.delivery_attempts WHERE outbox_id = ?', [$id]))
            ->toBe(['attempt_no' => 1, 'provider' => 'test_gateway', 'provider_message_id' => 'synthetic-ref-1', 'outcome' => 'accepted', 'error_code' => null]);
    });

    it('puts a failed notice back in the queue, waiting 5 minutes, then 10', function () {
        $id = nsdNotice('push');
        nsdClaim();

        expect(nsdAttempt($id, false, 'timeout'))->toBe('queued')
            ->and(nsdStatus($id))->toBe('queued')
            ->and((int) DB::scalar('SELECT round(extract(epoch FROM available_at - clock_timestamp()) / 60) FROM messaging.notification_outbox WHERE id = ?', [$id]))->toBe(5);

        DB::update("UPDATE messaging.notification_outbox SET status = 'sending' WHERE id = ?", [$id]);
        expect(nsdAttempt($id, false, 'timeout'))->toBe('queued')
            ->and((int) DB::scalar('SELECT round(extract(epoch FROM available_at - clock_timestamp()) / 60) FROM messaging.notification_outbox WHERE id = ?', [$id]))->toBe(10)
            ->and(DB::select('SELECT attempt_no, outcome, error_code FROM messaging.delivery_attempts WHERE outbox_id = ? ORDER BY attempt_no', [$id]))
            ->toHaveCount(2);
    });

    it('gives up once the next try would fall more than 24 hours after the notice', function (string $age, string $expected) {
        $id = nsdNotice('push', 'sending', "clock_timestamp() - interval '{$age}'");

        expect(nsdAttempt($id, false, 'timeout'))->toBe($expected)
            ->and(nsdStatus($id))->toBe($expected);
    })->with([
        '23h54m old' => ['23 hours 54 minutes', 'queued'],
        '23h56m old' => ['23 hours 56 minutes', 'failed'],
    ]);

    it('counts the tries so far', function () {
        $id = nsdNotice('push', 'sending', "clock_timestamp() - interval '1 hour'");
        DB::insert("INSERT INTO messaging.delivery_attempts (outbox_id, attempt_no, provider, outcome, error_code) SELECT ?, n, 'test_gateway', 'failed', 'timeout' FROM generate_series(1, 2) n", [$id]);
        nsdAttempt($id, false, 'timeout');

        expect((int) DB::scalar('SELECT max(attempt_no) FROM messaging.delivery_attempts WHERE outbox_id = ?', [$id]))->toBe(3)
            ->and((int) DB::scalar('SELECT round(extract(epoch FROM available_at - clock_timestamp()) / 60) FROM messaging.notification_outbox WHERE id = ?', [$id]))->toBe(20);
    });

    it('waits 5 minutes doubling each try, and keeps SMS out of the night', function (string $channel, int $tries, string $at, string $expected) {
        expect(DB::scalar(
            "SELECT to_char(messaging.retry_time(?, ?, ?::timestamptz) AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI')",
            [$channel, $tries, $at],
        ))->toBe($expected);
    })->with([
        'first' => ['push', 1, '2026-12-11 10:00+03', '2026-12-11 10:05'],
        'third' => ['push', 3, '2026-12-11 10:00+03', '2026-12-11 10:20'],
        'eighth' => ['email', 8, '2026-12-11 10:00+03', '2026-12-11 20:40'],
        'sms at night' => ['sms', 1, '2026-12-11 20:58+03', '2026-12-12 07:00'],
        'push at night' => ['push', 1, '2026-12-11 20:58+03', '2026-12-11 21:03'],
    ]);

    it('takes a try only for a notice being sent, and only with a yes or no', function () {
        $queued = nsdNotice('push');
        $sending = nsdNotice('sms', 'sending');

        expect(nsdAttempt($queued, true))->toBe('SQLSTATE 55000')
            ->and(nsdAttempt('01890000-0000-7000-8000-000000000000', true))->toBe('SQLSTATE 55000')
            ->and(nsdAttempt($sending, null))->toBe('SQLSTATE 22023')
            ->and(nsdAttempt($sending, false, null))->toBe('SQLSTATE 23514')
            ->and(nsdAttempt($sending, true, provider: 'Bad Name'))->toBe('SQLSTATE 23514')
            ->and(nsdAttempt($sending, false, 'no spaces allowed'))->toBe('SQLSTATE 23514')
            ->and(nsdAttempt($sending, true, ref: ''))->toBe('SQLSTATE 23514')
            ->and(DB::scalar('SELECT count(*) FROM messaging.delivery_attempts'))->toBe(0)
            ->and(nsdAs('gms_owner', fn () => DB::insert("INSERT INTO messaging.delivery_attempts (outbox_id, attempt_no, provider, outcome) VALUES (?, 0, 'test_gateway', 'accepted')", [$sending])))
            ->toBe('SQLSTATE 23514');
    });
});

describe('the records', function () {
    it('let a notice wait longer only for a retry', function () {
        $queued = nsdNotice('push', availableAt: "clock_timestamp() + interval '1 minute'");
        $sending = nsdNotice('sms', 'sending');
        $set = fn (string $id, string $sql) => nsdAs('gms_owner', fn () => DB::update("UPDATE messaging.notification_outbox SET {$sql} WHERE id = ?", [$id]));

        expect($set($queued, "available_at = available_at + interval '1 minute'"))->toBe('SQLSTATE 55000')
            ->and($set($sending, "available_at = available_at + interval '1 minute'"))->toBe('SQLSTATE 55000')
            ->and($set($sending, "status = 'queued', available_at = available_at - interval '1 minute'"))->toBe('SQLSTATE 55000')
            ->and($set($sending, "status = 'queued', available_at = available_at + interval '1 minute'"))->toBe(1);
    });

    it('are never changed, and removed only after 90 days', function (string $table) {
        $id = nsdNotice('push', 'sending');
        $row = fn (int $n, string $age): string => (string) ($table === 'messaging.delivery_attempts'
            ? DB::scalar("INSERT INTO messaging.delivery_attempts (outbox_id, attempt_no, provider, outcome, error_code, created_at) VALUES (?, ?, 'test_gateway', 'failed', 'timeout', clock_timestamp() - ?::interval) RETURNING id", [$id, $n, $age])
            : DB::scalar('INSERT INTO messaging.contact_reads (outbox_id, created_at) VALUES (?, clock_timestamp() - ?::interval) RETURNING id', [$id, $age]));
        $young = $row(1, '89 days');
        $old = $row(2, '91 days');
        $owner = fn (string $sql, string $row) => nsdAs('gms_owner', fn () => DB::affectingStatement($sql, [$row]));

        expect($owner("UPDATE {$table} SET created_at = created_at WHERE id = ?", $old))->toBe('SQLSTATE 55000')
            ->and($owner("DELETE FROM {$table} WHERE id = ?", $young))->toBe('SQLSTATE 55000')
            ->and($owner("DELETE FROM {$table} WHERE id = ?", $old))->toBe(1);
    })->with(['messaging.delivery_attempts', 'messaging.contact_reads']);
});

describe('a declared shutdown (#741, Q205)', function () {
    it('holds every channel while an internet shutdown is in force, then sends what waited once it ends', function () {
        $sms = nsdNotice('sms', createdAt: "clock_timestamp() - interval '2 hours'");
        $push = nsdNotice('push', createdAt: "clock_timestamp() - interval '2 hours'");
        $shutdown = nsdShutdown('internet', "clock_timestamp() - interval '3 hours'");

        expect(nsdClaim())->toBe([])
            ->and(nsdStatus($sms))->toBe('queued')
            ->and(nsdStatus($push))->toBe('queued');

        nsdEndShutdown($shutdown, "clock_timestamp() - interval '1 second'");
        $claimed = nsdClaim();

        expect(array_map(fn (object $n): string => $n->channel, $claimed))->toBe(['sms', 'push'])
            ->and(nsdStatus($sms))->toBe('sending');
    });

    it('holds SMS alone during an SMS shutdown, and every channel when both are off', function () {
        $sms = nsdNotice('sms');
        $push = nsdNotice('push');
        $shutdown = nsdShutdown('sms', "clock_timestamp() - interval '1 hour'");

        $claimed = nsdClaim();
        expect(array_map(fn (object $n): string => $n->id, $claimed))->toBe([$push])
            ->and(nsdStatus($sms))->toBe('queued');

        nsdEndShutdown($shutdown, "clock_timestamp() - interval '1 second'");
        $later = nsdNotice('push');
        nsdShutdown('both', "clock_timestamp() - interval '1 minute'");

        expect(nsdClaim())->toBe([])
            ->and(nsdStatus($sms))->toBe('queued')
            ->and(nsdStatus($later))->toBe('queued');
    });

    it('takes no account of a shutdown that has ended, and still cancels a held notice no longer allowed', function () {
        nsdShutdown('both', "clock_timestamp() - interval '2 days'", "clock_timestamp() - interval '1 day'");
        $sms = nsdNotice('sms');

        expect(array_map(fn (object $n): string => $n->id, nsdClaim()))->toBe([$sms]);

        $email = nsdNotice('email');
        nsdShutdown('internet', "clock_timestamp() - interval '1 minute'");

        expect(nsdClaim())->toBe([])
            ->and(nsdStatus($email))->toBe('cancelled');
    });

    it('lets no runtime role call the hold check itself', function () {
        foreach (['gms_citizen', 'gms_staff', 'gms_worker', 'gms_report', 'gms_audit', 'gms_migrator'] as $role) {
            expect(DB::scalar("SELECT has_function_privilege(?, 'messaging.channel_held(text, timestamptz)', 'EXECUTE')", [$role]))->toBeFalse($role);
        }
    });
});
