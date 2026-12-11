<?php

use App\Actions\Messaging\LintNoticeTemplates;
use App\Actions\Messaging\SendStaffAlerts;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Domain\Messaging\TemplateProblem;
use App\Models\StaffUser;
use App\Support\Messaging\NoticeGateways;
use App\Support\Messaging\StaffAlertRenderer;
use App\Support\Messaging\TemplateLinter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The staff alert sender (issue #204; notifications.md §5.3, §6; Q68-Q70),
| with fake gateways. Synthetic staff, numbers and addresses only; every
| test is rolled back.
*/

const SAS_PHONE = '+251911000080';

function sasStaff(string $name, ?string $channel = 'email', string $cadence = 'immediate', string $locale = 'en'): StaffUser
{
    $user = StaffUser::query()->findOrFail(test()->staff($name));
    if ($channel !== null) {
        DB::insert(
            'INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale, phone) VALUES (?, ?, ?, ?, ?)',
            [$user->id, $channel, $cadence, $locale, $channel === 'sms' ? SAS_PHONE : null],
        );
    }

    return $user;
}

/** A queued alert, as messaging.queue_staff_alerts would leave it, queued at $at (default: the clock, so each is later). */
function sasAlert(StaffUser $user, string $channel = 'email', string $cadence = 'immediate', int $count = 2, ?string $at = null): string
{
    return (string) DB::scalar(
        "INSERT INTO messaging.staff_alerts (staff_user_id, cadence, channel, locale, case_count, newest_item_at, status, queued_at)
         VALUES (?, ?, ?, 'en', ?, now(), 'queued', coalesce(?::timestamptz, clock_timestamp())) RETURNING id",
        [$user->id, $cadence, $channel, $count, $at],
    );
}

/** A time of day in Harar, $days from today there. */
function sasLocal(string $time, int $days = 0): string
{
    return (string) DB::scalar(
        "SELECT (((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::int) + ?::time) AT TIME ZONE 'Africa/Addis_Ababa'",
        [$days, $time],
    );
}

function sasShift(string $at, string $interval): string
{
    return (string) DB::scalar('SELECT ?::timestamptz + ?::interval', [$at, $interval]);
}

/** @return list<object{id: string, channel: string, locale: string, case_count: int, attempts: int, contact: string}> */
function sasClaim(string $channel, string $at, int $limit = 50): array
{
    return DB::select('SELECT * FROM messaging.claim_staff_alerts_at(?, ?, ?::timestamptz)', [$limit, $channel, $at]);
}

function sasRecord(string $alert, bool $accepted, ?string $error = null, ?string $providerId = null): string
{
    return (string) DB::scalar('SELECT messaging.record_staff_alert_attempt(?::uuid, ?, ?, ?, ?)', [$alert, 'fake', $accepted, $providerId, $error]);
}

/** Move a claim back in time, as if the sender had held it since $at. */
function sasHeldSince(string $alert, string $at): void
{
    DB::update('UPDATE messaging.staff_alerts SET claimed_at = ?::timestamptz WHERE id = ?', [$at, $alert]);
}

function sasRow(string $alert): object
{
    return DB::selectOne('SELECT * FROM messaging.staff_alerts WHERE id = ?', [$alert]);
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function sasState(string $sql, array $bindings = []): string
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

/** The error message of a statement, run in its own savepoint; '' when it passes. */
function sasMessage(string $sql, array $bindings = []): string
{
    DB::beginTransaction();
    try {
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return $e->getMessage();
    }
}

/** The sender run as gms_worker, kept in the test transaction. */
function sasSend(string $channel = 'email'): array
{
    DB::statement('SET ROLE gms_worker');
    try {
        return app(SendStaffAlerts::class)->handle($channel);
    } finally {
        DB::statement('RESET ROLE');
    }
}

function sasGateway(string $channel = 'email'): FakeNoticeGateway
{
    $gateway = app(NoticeGateways::class)->for($channel);
    if (! $gateway instanceof FakeNoticeGateway) {
        throw new RuntimeException('Not the fake gateway.');
    }

    return $gateway;
}

beforeEach(function () {
    config(['gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake']]);
});

it('claims the due alerts on one channel, with the person\'s current contact and language', function () {
    $mail = sasStaff('Mail Officer Sas');
    $text = sasStaff('Sms Officer Sas', 'sms');
    // Yesterday, so the claim's own clock_timestamp() is never before it.
    $at = sasLocal('10:00', -1);
    $first = sasAlert($mail, at: sasShift($at, '-2 minutes'));
    $second = sasAlert($mail, count: 3, at: sasShift($at, '-1 minute'));
    $sms = sasAlert($text, 'sms', at: sasShift($at, '-1 minute'));
    DB::update("UPDATE access.staff_alert_choices SET locale = 'om' WHERE staff_user_id = ?", [$mail->id]);

    $claimed = sasClaim('email', $at, 1);
    expect($claimed)->toHaveCount(1)
        ->and((array) $claimed[0])->toBe(['id' => $first, 'channel' => 'email', 'locale' => 'om', 'case_count' => 2, 'attempts' => 0, 'contact' => $mail->email])
        ->and(sasRow($first)->status)->toBe('sending')
        ->and(sasRow($first)->claimed_at)->not->toBeNull()
        ->and(sasRow($second)->status)->toBe('queued');

    expect(array_column(sasClaim('email', $at), 'id'))->toBe([$second])
        ->and(sasClaim('email', $at))->toBe([])
        ->and(sasRow($sms)->status)->toBe('queued');

    $phone = sasClaim('sms', $at);
    expect(array_column($phone, 'contact'))->toBe([SAS_PHONE])
        ->and(array_column($phone, 'locale'))->toBe(['en']);

    // A claim left more than 15 minutes is taken again.
    sasHeldSince($first, sasShift($at, '-15 minutes'));
    sasHeldSince($second, sasShift($at, '-16 minutes'));
    expect(array_column(sasClaim('email', $at), 'id'))->toBe([$second])
        ->and(DB::scalar('SELECT claimed_at > ?::timestamptz FROM messaging.staff_alerts WHERE id = ?', [$at, $second]))->toBeTrue();
});

it('cancels the alerts that may no longer go, on the claimed channel only', function () {
    $at = sasLocal('10:00');
    $fine = sasStaff('Fine Officer Sas');
    $optedOut = sasStaff('Opted Out Officer Sas');
    $moved = sasStaff('Moved Officer Sas');
    $daily = sasStaff('Daily Officer Sas');
    $gone = sasStaff('Gone Officer Sas');
    $late = sasStaff('Late Officer Sas');

    $alerts = [
        'fine' => sasAlert($fine, at: sasShift($at, '-5 hours -59 minutes')),
        'opted_out' => sasAlert($optedOut, at: $at),
        'opted_out_sms' => sasAlert($optedOut, 'sms', at: $at),
        'choice_changed' => sasAlert($moved, at: $at),
        'cadence_changed' => sasAlert($daily, at: $at),
        'account_disabled' => sasAlert($gone, at: $at),
        'stale' => sasAlert($late, at: sasShift($at, '-6 hours -1 minute')),
    ];
    DB::delete('DELETE FROM access.staff_alert_choices WHERE staff_user_id = ?', [$optedOut->id]);
    DB::update("UPDATE access.staff_alert_choices SET channel = 'sms', phone = ? WHERE staff_user_id = ?", [SAS_PHONE, $moved->id]);
    DB::update("UPDATE access.staff_alert_choices SET cadence = 'daily' WHERE staff_user_id = ?", [$daily->id]);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$gone->id]);

    expect(array_column(sasClaim('email', $at), 'id'))->toBe([$alerts['fine']]);

    $states = [];
    foreach ($alerts as $name => $id) {
        $row = sasRow($id);
        $states[$name] = [$row->status, $row->cancel_reason, $row->ended_at !== null];
    }
    expect($states)->toBe([
        'fine' => ['sending', null, false],
        'opted_out' => ['cancelled', 'opted_out', true],
        'opted_out_sms' => ['queued', null, false],
        'choice_changed' => ['cancelled', 'choice_changed', true],
        'cadence_changed' => ['cancelled', 'choice_changed', true],
        'account_disabled' => ['cancelled', 'account_disabled', true],
        'stale' => ['cancelled', 'stale', true],
    ]);

    // A claim held past 15 minutes is cancelled too once the person opts out.
    DB::delete('DELETE FROM access.staff_alert_choices WHERE staff_user_id = ?', [$fine->id]);
    sasHeldSince($alerts['fine'], sasShift($at, '-10 minutes'));
    expect(sasClaim('email', $at))->toBe([])
        ->and(sasRow($alerts['fine'])->status)->toBe('sending');
    sasHeldSince($alerts['fine'], sasShift($at, '-16 minutes'));
    expect(sasClaim('email', $at))->toBe([])
        ->and(sasRow($alerts['fine'])->cancel_reason)->toBe('opted_out');
});

it('claims no SMS from 21:00 to 07:00 local, but still cancels then, and email at any hour', function () {
    $text = sasStaff('Sms Officer Sas', 'sms');
    $mail = sasStaff('Mail Officer Sas');
    $evening = sasAlert($text, 'sms', at: sasLocal('20:30'));
    $mailAlert = sasAlert($mail, at: sasLocal('20:30'));

    expect(sasClaim('sms', sasLocal('21:00')))->toBe([])
        ->and(sasRow($evening)->status)->toBe('queued')
        ->and(array_column(sasClaim('email', sasLocal('21:00')), 'id'))->toBe([$mailAlert])
        ->and(array_column(sasClaim('sms', sasLocal('20:59')), 'id'))->toBe([$evening]);

    // Queued late in the evening, stale by the morning: cancelled during the quiet hours.
    $late = sasAlert($text, 'sms', at: sasLocal('20:45'));
    expect(sasClaim('sms', sasLocal('02:46', 1)))->toBe([])
        ->and(sasRow($late)->cancel_reason)->toBe('stale');

    $early = sasAlert($text, 'sms', at: sasLocal('06:30', 1));
    expect(sasClaim('sms', sasLocal('06:59', 1)))->toBe([])
        ->and(array_column(sasClaim('sms', sasLocal('07:00', 1)), 'id'))->toBe([$early]);
});

it('records each try: sent, back after 10 then 20 minutes, failed after the third', function () {
    $mail = sasStaff('Mail Officer Sas');
    $at = (string) DB::scalar('SELECT now()');
    $alert = sasAlert($mail);
    $ok = sasAlert($mail);

    sasClaim('email', $at);
    expect(sasRecord($ok, true, providerId: 'p-1'))->toBe('sent');
    $sent = sasRow($ok);
    expect([$sent->status, $sent->attempts, $sent->provider, $sent->provider_message_id, $sent->error_code, $sent->ended_at !== null])
        ->toBe(['sent', 1, 'fake', 'p-1', null, true]);

    expect(sasRecord($alert, false, 'timeout'))->toBe('queued');
    $row = sasRow($alert);
    expect([$row->status, $row->attempts, $row->error_code, $row->ended_at])->toBe(['queued', 1, 'timeout', null])
        ->and(DB::scalar("SELECT retry_at BETWEEN clock_timestamp() + interval '9 minutes' AND clock_timestamp() + interval '10 minutes' FROM messaging.staff_alerts WHERE id = ?", [$alert]))->toBeTrue();

    $retry = (string) $row->retry_at;
    expect(sasClaim('email', sasShift($retry, '-1 second')))->toBe([])
        ->and(array_column(sasClaim('email', $retry), 'attempts'))->toBe([1])
        ->and(sasRecord($alert, false, 'timeout'))->toBe('queued')
        ->and(DB::scalar("SELECT retry_at BETWEEN clock_timestamp() + interval '19 minutes' AND clock_timestamp() + interval '20 minutes' FROM messaging.staff_alerts WHERE id = ?", [$alert]))->toBeTrue();

    sasClaim('email', (string) sasRow($alert)->retry_at);
    expect(sasRecord($alert, false, 'rejected'))->toBe('failed');
    $failed = sasRow($alert);
    expect([$failed->status, $failed->attempts, $failed->error_code, $failed->retry_at, $failed->ended_at !== null])
        ->toBe(['failed', 3, 'rejected', null, true]);

    expect(sasMessage('SELECT messaging.record_staff_alert_attempt(?::uuid, ?, ?, NULL, NULL)', [$ok, 'fake', true]))
        ->toContain('only a staff alert being sent takes a try');
    expect(sasState('SELECT messaging.record_staff_alert_attempt(?::uuid, ?, ?, NULL, NULL)', [$ok, 'fake', true]))->toBe('55000')
        ->and(sasState('SELECT messaging.record_staff_alert_attempt(gen_random_uuid(), ?, ?, NULL, NULL)', ['fake', true]))->toBe('55000')
        ->and(sasState('SELECT messaging.record_staff_alert_attempt(?::uuid, ?, NULL, NULL, NULL)', [$ok, 'fake']))->toBe('22023')
        ->and(sasState('SELECT messaging.record_staff_alert_attempt(?::uuid, ?, false, NULL, NULL)', [$ok, 'fake']))->toBe('22023')
        ->and(sasState('SELECT * FROM messaging.claim_staff_alerts_at(0, ?, now())', ['email']))->toBe('22023')
        ->and(sasState('SELECT * FROM messaging.claim_staff_alerts_at(501, ?, now())', ['email']))->toBe('22023')
        ->and(sasState('SELECT * FROM messaging.claim_staff_alerts_at(NULL, ?, now())', ['email']))->toBe('22023')
        ->and(sasState('SELECT * FROM messaging.claim_staff_alerts_at(1, ?, now())', ['push']))->toBe('22023')
        ->and(sasState('SELECT * FROM messaging.claim_staff_alerts_at(1, NULL, now())'))->toBe('22023')
        ->and(sasState('SELECT * FROM messaging.claim_staff_alerts_at(1, ?, NULL)', ['email']))->toBe('22023')
        ->and(sasState('SELECT * FROM messaging.claim_staff_alerts_at(500, ?, now())', ['email']))->toBe('');
});

it('moves an alert only along the sender\'s steps and keeps what was queued', function () {
    $mail = sasStaff('Mail Officer Sas');
    $alert = sasAlert($mail);
    $empty = (string) DB::scalar(
        "INSERT INTO messaging.staff_alerts (staff_user_id, cadence, channel, locale, case_count, status, queued_at) VALUES (?, 'daily', 'email', 'en', 0, 'empty', now()) RETURNING id",
        [$mail->id],
    );
    $update = fn (string $set, string $id): string => sasState("UPDATE messaging.staff_alerts SET {$set} WHERE id = ?", [$id]);

    // A claim may not change what was queued with it.
    $claim = "status = 'sending', claimed_at = now()";
    expect($update($claim, $alert))->toBe('')
        ->and($update("{$claim}, case_count = 9", $alert))->toBe('55000')
        ->and($update("{$claim}, locale = 'am'", $alert))->toBe('55000')
        ->and($update("{$claim}, channel = 'sms'", $alert))->toBe('55000')
        ->and($update("{$claim}, cadence = 'daily'", $alert))->toBe('55000')
        ->and($update("{$claim}, queued_at = now() - interval '1 day'", $alert))->toBe('55000')
        ->and($update('case_count = 9', $alert))->toBe('55000')
        ->and($update($claim, $empty))->toBe('55000')
        ->and($update("status = 'sent', provider = 'fake', ended_at = now()", $alert))->toBe('55000')
        ->and($update("status = 'failed', ended_at = now()", $alert))->toBe('55000')
        ->and(sasState('DELETE FROM messaging.staff_alerts WHERE id = ?', [$alert]))->toBe('55000')
        ->and($update("status = 'cancelled', cancel_reason = 'stale', ended_at = now()", $alert))->toBe('');

    sasClaim('email', (string) DB::scalar('SELECT now()'));
    expect($update('attempts = 1', $alert))->toBe('')
        ->and(sasRecord($alert, false, 'busy'))->toBe('queued')
        ->and($update("{$claim}, attempts = 0", $alert))->toBe('55000')
        ->and($update("{$claim}, attempts = 1", $alert))->toBe('');
    sasClaim('email', (string) sasRow($alert)->retry_at);
    expect(sasRecord($alert, true))->toBe('sent')
        ->and(sasRow($alert)->error_code)->toBeNull()
        ->and(sasRow($alert)->retry_at)->toBeNull()
        ->and($update("status = 'queued', ended_at = NULL", $alert))->toBe('55000')
        ->and($update("status = 'cancelled', cancel_reason = 'stale'", $alert))->toBe('55000');

    $insert = "INSERT INTO messaging.staff_alerts (staff_user_id, cadence, channel, locale, case_count, newest_item_at, status, queued_at, claimed_at, attempts, provider, error_code, ended_at, cancel_reason)
               VALUES (?, 'immediate', 'email', 'en', 1, now(), ?, now(), ?::timestamptz, ?, ?, ?, ?::timestamptz, ?)";
    $id = $mail->id;
    expect(sasState($insert, [$id, 'held', null, 0, null, null, null, null]))->toBe('23514')
        ->and(sasState($insert, [$id, 'queued', null, 0, null, null, null, 'stale']))->toBe('23514')
        ->and(sasState($insert, [$id, 'cancelled', null, 0, null, null, null, 'stale']))->toBe('23514')
        ->and(sasState($insert, [$id, 'cancelled', null, 0, null, null, '2026-12-11 10:00+03', null]))->toBe('23514')
        ->and(sasState($insert, [$id, 'queued', null, 0, null, null, '2026-12-11 10:00+03', null]))->toBe('23514')
        ->and(sasState($insert, [$id, 'sending', null, 0, null, null, null, null]))->toBe('23514')
        ->and(sasState($insert, [$id, 'sent', null, 1, null, null, '2026-12-11 10:00+03', null]))->toBe('23514')
        ->and(sasState($insert, [$id, 'queued', null, 4, null, null, null, null]))->toBe('23514')
        ->and(sasState($insert, [$id, 'queued', null, 1, 'Fake Gateway', null, null, null]))->toBe('23514')
        ->and(sasState($insert, [$id, 'queued', null, 1, 'fake', 'bad code!', null, null]))->toBe('23514')
        ->and(sasState($insert, [$id, 'cancelled', null, 0, null, null, '2026-12-11 10:00+03', 'bored']))->toBe('23514')
        ->and(sasState($insert, [$id, 'sending', '2026-12-11 10:00+03', 0, null, null, null, null]))->toBe('')
        ->and(sasState($insert, [$id, 'sent', '2026-12-11 10:00+03', 1, 'fake', null, '2026-12-11 10:01+03', null]))->toBe('')
        ->and(sasState($insert, [$id, 'cancelled', null, 0, null, null, '2026-12-11 10:00+03', 'stale']))->toBe('');
});

it('lets only the worker claim and record', function () {
    $callers = fn (string $function): array => array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report') AND has_function_privilege(r.oid, ?::regprocedure, 'EXECUTE') ORDER BY r.rolname",
        [$function],
    ), 'rolname');

    expect($callers('messaging.claim_staff_alerts(integer, text)'))->toBe(['gms_worker'])
        ->and($callers('messaging.claim_staff_alerts_at(integer, text, timestamptz)'))->toBe([])
        ->and($callers('messaging.record_staff_alert_attempt(uuid, text, boolean, text, text)'))->toBe(['gms_worker']);
});

it('sends each due email alert with only the count, in the chosen language with its fallback', function () {
    $en = sasStaff('English Officer Sas');
    $am = sasStaff('Amharic Officer Sas', locale: 'am');
    $har = sasStaff('Harari Officer Sas', locale: 'har');
    $alerts = [sasAlert($en, count: 3), sasAlert($am, count: 1), sasAlert($har, count: 12)];

    expect(sasSend())->toBe(['claimed' => 3, 'sent' => 3, 'retried' => 0, 'failed' => 0]);

    $sent = array_map(fn ($m): array => [$m->reference, $m->to, $m->text, $m->discreet], sasGateway()->sent);
    expect($sent)->toBe([
        [$alerts[0], $en->email, 'Harari GMS: you have 3 cases that need attention.', false],
        [$alerts[1], $am->email, 'ሐረሪ GMS፦ ትኩረት የሚሹ 1 ጉዳዮች አሉዎት።', false],
        [$alerts[2], $har->email, 'ሐረሪ GMS፦ ትኩረት የሚሹ 12 ጉዳዮች አሉዎት።', false],
    ]);
    expect(DB::scalar("SELECT count(*) FROM messaging.staff_alerts WHERE status = 'sent' AND provider = 'fake'"))->toBe(3);
});

it('sends a failed or thrown try back to the queue', function () {
    $mail = sasStaff('Mail Officer Sas');
    $busy = sasAlert($mail);
    $thrown = sasAlert($mail);
    sasGateway()->answers = [DeliveryResult::failed('busy'), new RuntimeException('synthetic outage')];

    expect(sasSend())->toBe(['claimed' => 2, 'sent' => 0, 'retried' => 2, 'failed' => 0])
        ->and([sasRow($busy)->error_code, sasRow($thrown)->error_code])->toBe(['busy', 'gateway_error'])
        ->and(sasSend())->toBe(['claimed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0]);
});

it('claims nothing on a channel without a gateway', function () {
    config(['gms.notice_gateways' => ['sms' => 'fake']]);
    app()->forgetInstance(NoticeGateways::class);
    $alert = sasAlert(sasStaff('Mail Officer Sas'));

    expect(fn () => sasSend())->toThrow(GatewayNotConfigured::class)
        ->and(sasRow($alert)->status)->toBe('queued')
        ->and(fn () => sasSend('push'))->toThrow(InvalidArgumentException::class);
});

it('runs from the command on the enabled channels', function () {
    config(['gms.notice_channels' => ['email']]);
    sasAlert(sasStaff('Mail Officer Sas'));

    $this->artisan('gms:staff-alerts-send')
        ->expectsOutput('email: claimed 1, sent 1, retried 0, failed 0.')
        ->assertSuccessful();
});

it('renders only a count of one or more, and lints the alert text like the citizen notices', function () {
    expect(fn () => app(StaffAlertRenderer::class)->render('en', 0))->toThrow(InvalidArgumentException::class);

    $linter = new TemplateLinter([], ['count' => LintNoticeTemplates::LONGEST_COUNT]);
    $english = 'Harari GMS: you have :count cases that need attention.';
    expect($linter->lint('staff.alert', 'en', $english, $english))->toBe([])
        ->and(array_column($linter->lint('staff.alert', 'en', 'Harari GMS: case :tag.', $english), 'problem'))
        ->toContain(TemplateProblem::UnknownVariable);

    $problems = array_filter(app(LintNoticeTemplates::class)->handle(), fn (array $p): bool => $p['template'] === 'staff.alert');
    expect($problems)->toBe([]);
});
