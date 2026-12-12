<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The citizen sees the network shutdowns that paused their case (issue
| #358; sla-escalation.md §7.5; Q139). Synthetic cases and staff only; the
| shutdowns are written straight into sla.shutdown_declarations as the
| owner, and the case is filed five days back.
*/

const CSD_REASON = 'Synthetic: mobile internet is off in the region.';

beforeEach(function () {
    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => '492107',
    ])->assertCreated();

    $this->case = $filed->json('case_id');
    $this->proof = $filed->json('proof');

    DB::statement('RESET ROLE');
    $this->head = $this->staff('Head Csd');
    DB::update("UPDATE cases.cases SET created_at = now() - interval '5 days' WHERE id = ?", [$this->case]);
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

function csdApi(?string $proof = null): TestResponse
{
    $proof ??= test()->proof;
    $headers = $proof === '' ? [] : ['Authorization' => "Bearer {$proof}"];

    return test()->getJson('/api/v1/cases/'.test()->case.'/shutdowns', $headers);
}

/** Runs $callback as the owner, then goes back to gms_citizen. */
function csdAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** A shutdown from $from to $to (SQL intervals back from now), or still going on. */
function csdShutdown(string $from, ?string $to = null, string $kind = 'internet'): void
{
    csdAsOwner(function () use ($from, $to, $kind): void {
        $grant = fn (string $action, string $at): string => (string) DB::scalar(
            "INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at)
             VALUES (?, ?, now() - ?::interval, now() - ?::interval + interval '5 minutes') RETURNING id",
            [test()->head, $action, $at, $at],
        );
        DB::insert(
            'INSERT INTO sla.shutdown_declarations (kind, declared_by, declared_at, started_at, reason, public_note_key, declare_step_up_id,
                                                    ended_at, ended_by, end_recorded_at, end_reason, end_step_up_id)
             VALUES (?, ?, now() - ?::interval, now() - ?::interval, ?, ?, ?,
                     now() - ?::interval, ?, now() - ?::interval, ?, ?)',
            [$kind, test()->head, $from, $from, CSD_REASON, "sla.shutdown.{$kind}", $grant('sla.shutdown_declare', $from),
                $to, $to === null ? null : test()->head, $to, $to === null ? null : 'Synthetic: the network is back.',
                $to === null ? null : $grant('sla.shutdown_end', $to)],
        );
    });
}

/** now() less $ago, in Addis Ababa time, as the API writes it. */
function csdAt(string $ago): string
{
    return csdAsOwner(fn (): string => (string) DB::scalar(
        "SELECT to_char((now() - ?::interval) AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD\"T\"HH24:MI:SS\"+03:00\"')",
        [$ago],
    ));
}

it('lists no shutdown when there was none, and none without the case proof', function () {
    csdApi()->assertOk()->assertExactJson(['shutdowns' => []])->assertHeader('Cache-Control', 'no-store, private');

    csdApi('')->assertNotFound()->assertJsonPath('message', __('api.case.not_found'));
    csdApi('not-a-proof')->assertNotFound();
});

it('gives each shutdown in the case\'s life, oldest first, with its Addis Ababa times, kind and note key, and nothing else', function () {
    csdShutdown('2 days', '1 day', 'sms');
    csdShutdown('10 days', '9 days');
    csdShutdown('1 hour');
    csdShutdown('6 days', '4 days', 'both');
    // Another case changes nothing.
    csdAsOwner(fn (): string => $this->case('HR-2026-CSD03', null));

    $response = csdApi()->assertOk();

    expect($response->json('shutdowns'))->toBe([
        ['started_at' => csdAt('6 days'), 'ended_at' => csdAt('4 days'), 'kind' => 'both', 'note_key' => 'sla.shutdown.both'],
        ['started_at' => csdAt('2 days'), 'ended_at' => csdAt('1 day'), 'kind' => 'sms', 'note_key' => 'sla.shutdown.sms'],
        ['started_at' => csdAt('1 hour'), 'ended_at' => null, 'kind' => 'internet', 'note_key' => 'sla.shutdown.internet'],
    ])
        ->and($response->getContent())->not->toContain(CSD_REASON)
        ->and($response->getContent())->not->toContain('network is back')
        ->and($response->getContent())->not->toContain((string) test()->head);
});

it('stops at the day the case closed', function () {
    csdShutdown('6 days', '4 days');
    csdShutdown('2 days', '1 day');
    csdAsOwner(function (): void {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update(
            "UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now() - interval '3 days', state_changed_at = now() - interval '3 days' WHERE id = ?",
            [test()->case],
        );
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    });

    expect(array_column(csdApi()->assertOk()->json('shutdowns'), 'started_at'))->toBe([csdAt('6 days')]);
});

it('counts a shutdown that ended just after filing, and not one that ended just before', function () {
    csdShutdown('8 days', '5 days 1 minute');
    csdShutdown('5 days 1 hour', '4 days 23 hours 59 minutes');

    expect(array_column(csdApi()->assertOk()->json('shutdowns'), 'started_at'))->toBe([csdAt('5 days 1 hour')]);
});

it('shows the shutdowns of the case the proof opens only', function () {
    csdShutdown('2 days', '1 day');
    $other = csdAsOwner(fn (): string => $this->case('HR-2026-CSD02', null));

    test()->getJson("/api/v1/cases/{$other}/shutdowns", ['Authorization' => 'Bearer '.test()->proof])->assertNotFound();
});

it('keeps the list to the citizen site', function (string $role) {
    $denied = csdAsOwner(fn (): bool => test()->asRole($role, null, fn (): bool => test()->isDenied(
        fn () => DB::select('SELECT * FROM citizen.case_shutdowns(?::uuid, ?)', [test()->case, test()->proof]),
    )));

    expect($denied)->toBeTrue();
})->with(['gms_staff', 'gms_worker']);
