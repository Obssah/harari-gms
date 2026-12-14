<?php

use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| The case's hearings and the shutdowns that paused it, on the citizen
| site (screen A17; issue #878; Q134, Q139, Q254), with the proof the
| session holds. The rules are the API's; the page never shows a
| hearing's title or outcome, or why a shutdown was declared. Synthetic
| data only.
*/

const TTM_PIN = '492107';

const TTM_TITLE = 'Synthetic: hearing with the land office head';

const TTM_OUTCOME = 'Synthetic: the officer met the filer.';

const TTM_REASON = 'Synthetic: the operator cut the regional network.';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => TTM_PIN,
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => TTM_PIN])->assertRedirect('/en/track/case');

    DB::statement('RESET ROLE');
    $this->officer = $this->staff('Officer Ttm');
    DB::update("UPDATE cases.cases SET created_at = now() - interval '5 days' WHERE id = ?", [$this->case]);
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as the owner, then back to gms_citizen. */
function ttmAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** A hearing on the case $days from today at $time Addis Ababa time; its id. */
function ttmHearing(int $days, string $time, ?string $place = 'Woreda 03 office, room 4'): string
{
    return ttmAsOwner(fn (): string => (string) DB::scalar(
        "INSERT INTO cases.tasks (case_id, kind, title, assignee_staff_id, due_on, starts_at, place, created_by, created_role)
         VALUES (?, 'hearing', ?, ?, (now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::integer,
                 (((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::integer) + ?::time) AT TIME ZONE 'Africa/Addis_Ababa', ?, ?, 'case_officer')
         RETURNING id",
        [test()->case, TTM_TITLE, test()->officer, $days, $days, $time, $place, test()->officer],
    ));
}

function ttmCloseHearing(string $task, string $status): void
{
    ttmAsOwner(fn () => DB::update(
        'UPDATE cases.tasks SET status = ?, outcome = ?, closed_by = ?, closed_role = ?, closed_at = clock_timestamp() WHERE id = ?',
        [$status, TTM_OUTCOME, test()->officer, 'case_officer', $task],
    ));
}

/** A shutdown that started $from ago and, unless null, ended $to ago. */
function ttmShutdown(string $from, ?string $to = null, string $kind = 'internet', ?string $note = null): void
{
    ttmAsOwner(function () use ($from, $to, $kind, $note): void {
        $grant = fn (string $action, string $at): string => (string) DB::scalar(
            "INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at)
             VALUES (?, ?, now() - ?::interval, now() - ?::interval + interval '5 minutes') RETURNING id",
            [test()->officer, $action, $at, $at],
        );
        DB::insert(
            'INSERT INTO sla.shutdown_declarations (kind, declared_by, declared_at, started_at, reason, public_note_key, declare_step_up_id,
                                                    ended_at, ended_by, end_recorded_at, end_reason, end_step_up_id)
             VALUES (?, ?, now() - ?::interval, now() - ?::interval, ?, ?, ?,
                     now() - ?::interval, ?, now() - ?::interval, ?, ?)',
            [$kind, test()->officer, $from, $from, TTM_REASON, $note ?? "sla.shutdown.{$kind}", $grant('sla.shutdown_declare', $from),
                $to, $to === null ? null : test()->officer, $to, $to === null ? null : 'Synthetic: the network is back.',
                $to === null ? null : $grant('sla.shutdown_end', $to)],
        );
    });
}

/** now() less $ago, as the page shows it in English: the citizen's calendar and the time. */
function ttmShown(string $ago): string
{
    $at = ttmAsOwner(fn (): string => (string) DB::scalar('SELECT (now() - ?::interval)::text', [$ago]));

    return app(EthiopianCalendar::class)->format(CarbonImmutable::parse($at), 'en', withTime: true);
}

function ttmPage(): string
{
    return (string) test()->get('/en/track/case')->assertOk()->getContent();
}

it('shows neither section while the case has no hearing and was never paused', function () {
    expect(ttmPage())->not->toContain('data-case="hearings"')
        ->and(ttmPage())->not->toContain('data-case="pauses"');
});

it('shows each hearing with its day, time, place and status, never its title or outcome', function () {
    $held = ttmHearing(-2, '14:00');
    ttmCloseHearing($held, 'done');
    $cancelled = ttmHearing(5, '11:15', null);
    ttmCloseHearing($cancelled, 'cancelled');
    ttmHearing(3, '09:30');

    $html = ttmPage();

    expect($html)->toContain('data-case="hearings"')
        ->and(substr_count($html, 'data-hearing="'))->toBe(3)
        ->and($html)->toContain('data-hearing="held"')
        ->and($html)->toContain('data-hearing="planned"')
        ->and($html)->toContain('data-hearing="cancelled"')
        ->and($html)->toContain('09:30')
        ->and($html)->toContain('14:00')
        ->and($html)->toContain(e(__('track.hearings.place', ['place' => 'Woreda 03 office, room 4'], 'en')))
        ->and($html)->not->toContain('hearing with the land office head')
        ->and($html)->not->toContain('the officer met the filer');

    // Soonest first: held, then planned, then cancelled.
    expect(strpos($html, 'data-hearing="held"'))->toBeLessThan(strpos($html, 'data-hearing="planned"'))
        ->and(strpos($html, 'data-hearing="planned"'))->toBeLessThan(strpos($html, 'data-hearing="cancelled"'));
});

it('shows each shutdown pause with its times and public note, never the reason', function () {
    ttmShutdown('3 days', '2 days');
    ttmShutdown('5 hours', null, 'both');

    $html = ttmPage();

    expect($html)->toContain('data-case="pauses"')
        ->and($html)->toContain('data-pause="ended"')
        ->and($html)->toContain('data-pause="ongoing"')
        ->and($html)->toContain(e(__('track.pauses.between', ['from' => ttmShown('3 days'), 'to' => ttmShown('2 days')], 'en')))
        ->and($html)->toContain(e(__('track.pauses.since', ['from' => ttmShown('5 hours')], 'en')))
        ->and($html)->toContain(e(__('sla.shutdown.internet', [], 'en')))
        ->and($html)->toContain(e(__('sla.shutdown.both', [], 'en')))
        ->and($html)->not->toContain('the operator cut the regional network')
        ->and($html)->not->toContain('the network is back');
});

it('falls back to the kind\'s note when the shutdown\'s own note has no text yet', function () {
    ttmShutdown('2 days', '1 day', 'sms', 'sla.shutdown.not_written_yet');

    $html = ttmPage();

    expect($html)->toContain(e(__('sla.shutdown.sms', [], 'en')))
        ->and($html)->not->toContain('sla.shutdown.not_written_yet');
});
