<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The citizen hears of a hearing and sees it on /api/v1 (C05e, A17; issue
| #348; Q134). Synthetic cases and staff only; the hearings are written
| straight into cases.tasks as the owner.
*/

const CHR_TITLE = 'Hearing with the kebele land officer';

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
    $this->officer = $this->staff('Officer Chr');
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

function chrApi(?string $proof = null): TestResponse
{
    $proof ??= test()->proof;
    $headers = $proof === '' ? [] : ['Authorization' => "Bearer {$proof}"];

    return test()->getJson('/api/v1/cases/'.test()->case.'/hearings', $headers);
}

/** Runs $callback as the owner, then goes back to gms_citizen. */
function chrAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** A task of $kind on the case, $days from today; a hearing starts at $time Addis Ababa time. */
function chrTask(string $kind = 'hearing', int $days = 3, string $time = '09:30', ?string $case = null): string
{
    return chrAsOwner(fn (): string => (string) DB::scalar(
        "INSERT INTO cases.tasks (case_id, kind, title, assignee_staff_id, due_on, starts_at, place, created_by, created_role)
         VALUES (?, ?, ?, ?, (now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::integer,
                 CASE WHEN ? = 'hearing' THEN (((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::integer) + ?::time) AT TIME ZONE 'Africa/Addis_Ababa' END,
                 CASE WHEN ? = 'task' THEN NULL ELSE 'Woreda 03 office, room 4' END, ?, 'case_officer')
         RETURNING id",
        [$case ?? test()->case, $kind, CHR_TITLE, test()->officer, $days, $kind, $days, $time, $kind, test()->officer],
    ));
}

function chrClose(string $task, string $status): void
{
    chrAsOwner(fn () => DB::update(
        'UPDATE cases.tasks SET status = ?, outcome = ?, closed_by = ?, closed_role = ?, closed_at = clock_timestamp() WHERE id = ?',
        [$status, 'The officer met the filer.', test()->officer, 'case_officer', $task],
    ));
}

/** The events of the case's notices on $channel, as "status:event,event", oldest first. */
function chrNotices(string $channel = 'push', ?string $case = null): array
{
    return chrAsOwner(fn (): array => array_map(
        fn (object $r): string => $r->status.':'.$r->events,
        DB::select(
            "SELECT status, array_to_string(events, ',') AS events FROM messaging.notification_outbox WHERE case_id = ? AND channel = ? ORDER BY created_at, id",
            [$case ?? test()->case, $channel],
        ),
    ));
}

function chrChoosePush(): void
{
    chrAsOwner(fn () => DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels) VALUES (?, ARRAY['push'])", [test()->case]));
}

/** The day $days from today in Addis Ababa, Y-m-d. */
function chrDay(int $days): string
{
    return chrAsOwner(fn (): string => (string) DB::scalar("SELECT ((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::integer)::text", [$days]));
}

it('lists no hearing before one is set, and none without the case proof', function () {
    chrApi()->assertOk()->assertExactJson(['hearings' => []])->assertHeader('Cache-Control', 'no-store, private');

    chrApi('')->assertNotFound()->assertJsonPath('message', __('api.case.not_found'));
    chrApi('not-a-proof')->assertNotFound();
});

it('gives each hearing, soonest first, with its Addis Ababa time, place and status, and nothing else', function () {
    $later = chrTask(days: 6, time: '14:00');
    $sooner = chrTask(days: 2, time: '08:15');
    $held = chrTask(days: 4);
    $called = chrTask(days: 5);
    chrTask('task');
    chrTask('field_visit');
    chrClose($held, 'done');
    chrClose($called, 'cancelled');

    $response = chrApi()->assertOk();

    expect($response->json('hearings'))->toBe([
        ['id' => $sooner, 'starts_at' => chrDay(2).'T08:15:00+03:00', 'place' => 'Woreda 03 office, room 4', 'status' => 'planned'],
        ['id' => $held, 'starts_at' => chrDay(4).'T09:30:00+03:00', 'place' => 'Woreda 03 office, room 4', 'status' => 'held'],
        ['id' => $called, 'starts_at' => chrDay(5).'T09:30:00+03:00', 'place' => 'Woreda 03 office, room 4', 'status' => 'cancelled'],
        ['id' => $later, 'starts_at' => chrDay(6).'T14:00:00+03:00', 'place' => 'Woreda 03 office, room 4', 'status' => 'planned'],
    ])
        ->and($response->getContent())->not->toContain(CHR_TITLE)
        ->and($response->getContent())->not->toContain('met the filer')
        ->and($response->getContent())->not->toContain((string) test()->officer);
});

it('shows only the hearings of the case the proof opens', function () {
    $other = chrAsOwner(fn (): string => $this->case('HR-2026-CHR02', null));
    chrTask(case: $other);

    chrApi()->assertOk()->assertExactJson(['hearings' => []]);
});

it('tells the citizen of a hearing set and of one cancelled, on their chosen channels', function () {
    chrChoosePush();
    $hearing = chrTask();
    chrClose($hearing, 'cancelled');

    expect(chrNotices())->toBe(['queued:hearing_set,hearing_cancelled'])
        ->and(chrNotices('sms'))->toBe([]);
});

it('says nothing of a task, a field visit or a hearing being held', function () {
    chrChoosePush();
    chrTask('task');
    chrTask('field_visit');
    expect(chrNotices())->toBe([]);

    $hearing = chrTask();
    chrClose($hearing, 'done');

    expect(chrNotices())->toBe(['queued:hearing_set']);
});

it('says nothing to a citizen who chose no channel', function () {
    chrTask();

    expect(chrNotices())->toBe([]);
});

it('tells of a cancelled hearing once, not when its row is written again', function () {
    $hearing = chrTask();
    chrClose($hearing, 'cancelled');
    chrChoosePush();
    chrAsOwner(fn () => DB::update('UPDATE cases.tasks SET status = status WHERE id = ?', [$hearing]));

    expect(chrNotices())->toBe([]);
});
