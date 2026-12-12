<?php

use App\Actions\Messaging\SendRatingReminders;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The citizen is reminded that the rating window ends in 3 days (issue
| #356; notifications.md §4; Q138). Synthetic cases only; every test is
| rolled back.
*/

const RWE_OFFICE = '00000000-0000-7000-8000-0000000005a1';

/** Puts $case in $state, changed $ago ago (an SQL interval). */
function rweState(string $state, string $ago, ?string $case = null): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = ?, state_changed_at = clock_timestamp() - ?::interval,
                closure_reason = CASE WHEN ? = 'closed' THEN 'resolved' END,
                closed_at = CASE WHEN ? = 'closed' THEN clock_timestamp() END
          WHERE id = ?",
        [$state, $ago, $state, $state, $case ?? test()->case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** The reminder run as $role: the count sent, or "SQLSTATE x". */
function rweRemind(string $role = 'gms_worker'): mixed
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.$role);
        $sent = DB::scalar('SELECT messaging.send_rating_reminders()');
        DB::statement('RESET ROLE');
        DB::commit();

        return $sent;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'SQLSTATE '.$e->getCode();
    }
}

function rweChannel(?string $case = null): void
{
    DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels) VALUES (?, '{push}')", [$case ?? test()->case]);
}

/** The case's notice events on push, as "status:event,event", oldest first. */
function rweNotices(?string $case = null): array
{
    return array_map(
        fn (object $r): string => $r->status.':'.$r->events,
        DB::select(
            "SELECT status, array_to_string(events, ',') AS events FROM messaging.notification_outbox WHERE case_id = ? AND channel = 'push' ORDER BY created_at, id",
            [$case ?? test()->case],
        ),
    );
}

/** Publishes a version of the default standard policy with a rating window of $days, and files the test case under it. */
function rweWindow(int $days): void
{
    DB::insert(
        "INSERT INTO sla.sla_policy_versions (policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
            appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel, no_reply_days_without_channel, reopen_days,
            at_risk_pct, extension_max_days, extension_max_count)
         SELECT v.policy_id, v.version + 1, v.ack_paper_working_days, v.first_response_working_days, v.resolution_days,
            v.appeal_days, ?, v.transfer_cap, v.no_reply_days_with_channel, v.no_reply_days_without_channel, v.reopen_days,
            v.at_risk_pct, v.extension_max_days, v.extension_max_count
         FROM sla.sla_policy_versions v JOIN sla.sla_policies p ON p.id = v.policy_id
         WHERE p.category_id IS NULL AND p.priority = 'standard'
         ORDER BY v.version DESC LIMIT 1",
        [$days],
    );
    test()->case = test()->case('HR-2026-RWE03', RWE_OFFICE);
}

function rweReminders(?string $case = null): int
{
    return (int) DB::scalar('SELECT count(*) FROM messaging.rating_reminders WHERE case_id = ?', [$case ?? test()->case]);
}

beforeEach(function () {
    $this->case = $this->case('HR-2026-RWE01', RWE_OFFICE);
});

it('reminds the citizen 3 days before the 14-day rating window ends, once, and audits the last day', function () {
    rweState('resolved', '11 days 1 hour');
    rweChannel();

    expect(rweRemind())->toBe(1)
        ->and(rweNotices())->toBe(['queued:rating_window_ending'])
        ->and(rweReminders())->toBe(1)
        ->and(json_decode((string) DB::scalar(
            "SELECT data FROM audit.events WHERE case_id = ? AND action = 'case.rating_reminded' AND subject = ? AND actor_kind = 'system'",
            [test()->case, 'cases.cases:'.test()->case],
        ), true))->toBe(['rate_by' => (string) DB::scalar(
            "SELECT ((clock_timestamp() - interval '11 days 1 hour' + interval '14 days') AT TIME ZONE 'Africa/Addis_Ababa')::date::text",
        )])
        ->and(rweRemind())->toBe(0)
        ->and(rweNotices())->toBe(['queued:rating_window_ending']);
});

it('reminds only in the last 3 days of the window', function (string $ago, int $expected) {
    rweState('resolved', $ago);

    expect(rweRemind())->toBe($expected)
        ->and(rweReminders())->toBe($expected);
})->with([
    'day 10' => ['10 days 23 hours', 0],
    'day 11' => ['11 days 1 minute', 1],
    'last minute' => ['13 days 23 hours 59 minutes', 1],
    'window over' => ['14 days 1 minute', 0],
]);

it('reminds only a case waiting for its rating', function (string $state) {
    rweState($state, '12 days');

    expect(rweRemind())->toBe(0);
})->with(['investigation', 'pending_approval', 'appeal', 'closed']);

it('reminds again after a new decision on the same case', function () {
    rweState('resolved', '12 days');
    expect(rweRemind())->toBe(1);

    rweState('resolved', '11 days 12 hours');

    expect(rweRemind())->toBe(1)
        ->and(rweReminders())->toBe(2);
});

it('follows the rating window of the case\'s own policy version', function (int $days, string $ago, int $expected) {
    rweWindow($days);
    rweState('resolved', $ago);

    expect(rweRemind())->toBe($expected);
})->with([
    '30 days, day 26' => [30, '26 days 1 hour', 0],
    '30 days, day 27' => [30, '27 days 1 hour', 1],
    '4 days, day 1' => [4, '1 day 1 hour', 1],
    '3 days, at once' => [3, '1 hour', 0],
    '3 days, last day' => [3, '2 days 1 hour', 0],
]);

it('records a case with no channel, which sends nothing', function () {
    rweState('resolved', '12 days');

    expect(rweRemind())->toBe(1)
        ->and(rweReminders())->toBe(1)
        ->and(rweNotices())->toBe([]);
});

it('reminds the oldest decision first', function () {
    $other = $this->case('HR-2026-RWE02', RWE_OFFICE);
    rweState('resolved', '12 days');
    rweState('resolved', '13 days', $other);

    expect(rweRemind())->toBe(2)
        ->and(array_column(DB::select(
            "SELECT case_id FROM audit.events WHERE action = 'case.rating_reminded' ORDER BY id",
        ), 'case_id'))->toBe([$other, test()->case]);
});

it('keeps the reminders to the reminder run', function (string $role) {
    rweState('resolved', '12 days');

    expect(rweRemind($role))->toBe('SQLSTATE 42501')
        ->and(test()->asRole($role, null, fn () => test()->isDenied(fn () => DB::select('SELECT * FROM messaging.rating_reminders'))))->toBeTrue();
})->with(['gms_staff', 'gms_citizen']);

it('runs from the command and the action, as the worker', function () {
    rweState('resolved', '12 days');

    $this->artisan('gms:rating-reminders')
        ->expectsOutputToContain('Sent 1 rating reminder(s).')
        ->assertSuccessful();

    expect($this->asRole('gms_worker', null, fn () => app(SendRatingReminders::class)->handle()))->toBe(0);
});
