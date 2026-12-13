<?php

use App\Actions\Sla\HolidayDates;
use App\Domain\Sla\ClockUnit;
use App\Domain\Sla\DeadlineCalculator;
use App\Domain\Sla\Pause;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Case clocks and pauses (issue #123; domain-model.md §1.6;
| sla-escalation.md §2, §9). Synthetic cases and dates only. Times are
| written in local Addis Ababa time unless they end in Z.
*/

const SCL_TZ = 'Africa/Addis_Ababa';

function sclAt(string $local): string
{
    return CarbonImmutable::parse($local, SCL_TZ)->utc()->toIso8601ZuluString();
}

function sclShow(string $instant): string
{
    return CarbonImmutable::parse($instant)->setTimezone(SCL_TZ)->format('Y-m-d H:i:s');
}

/** A case registered at $at (UTC instant), as test set-up. */
function sclCase(string $at, bool $urgent = false): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, is_urgent, created_at, state_changed_at) VALUES (?, ?, ?, ?) RETURNING id',
        ['GMS-2019-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT), $urgent, $at, $at],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** Move a case straight into a state at $at, as test set-up. */
function sclMove(string $caseId, string $state, string $at, bool $transfer = false): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = ?, transfer_count = transfer_count + ?, closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $at, $transfer ? 1 : 0, $state === 'closed' ? 'withdrawn' : null, $state === 'closed' ? $at : null, $caseId],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** @return list<object> */
function sclClocks(string $caseId, ?string $kind = null): array
{
    return DB::select(
        "SELECT id, kind, generation, policy_version_id, to_char(started_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS started_at,
                to_char(original_due_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS original_due_at,
                to_char(due_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS due_at,
                to_char(stopped_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS stopped_at,
                paused_seconds, met_original
         FROM sla.case_clocks WHERE case_id = ? AND (?::text IS NULL OR kind = ?) ORDER BY kind, generation",
        [$caseId, $kind, $kind],
    );
}

function sclRunning(string $caseId, string $kind): object
{
    $running = array_values(array_filter(sclClocks($caseId, $kind), fn (object $k): bool => $k->stopped_at === null));
    expect($running)->toHaveCount(1);

    return $running[0];
}

/** A shutdown from $from to $to (or still open), as test set-up. */
function sclShutdown(string $from, ?string $to = null, ?string $declaredAt = null): string
{
    $declaredAt ??= $from;
    $head = test()->staff('Head '.bin2hex(random_bytes(3)));
    $grant = DB::scalar(
        "INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at) VALUES (?, 'sla.shutdown_declare', ?, ?::timestamptz + interval '5 minutes') RETURNING id",
        [$head, $declaredAt, $declaredAt],
    );
    $id = (string) DB::scalar(
        "INSERT INTO sla.shutdown_declarations (kind, declared_by, declared_at, started_at, reason, public_note_key, declare_step_up_id)
         VALUES ('internet', ?, ?, ?, 'Synthetic: mobile internet is off.', 'sla.shutdown.internet', ?) RETURNING id",
        [$head, $declaredAt, $from, $grant],
    );
    if ($to !== null) {
        sclEndShutdown($id, $head, $to);
    }

    return $id;
}

function sclEndShutdown(string $id, ?string $by, string $to): void
{
    $by ??= (string) DB::scalar('SELECT declared_by FROM sla.shutdown_declarations WHERE id = ?', [$id]);
    $grant = DB::scalar(
        "INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at) VALUES (?, 'sla.shutdown_end', ?, ?::timestamptz + interval '5 minutes') RETURNING id",
        [$by, $to, $to],
    );
    DB::update(
        "UPDATE sla.shutdown_declarations SET ended_at = ?, ended_by = ?, end_recorded_at = ?, end_reason = 'Synthetic: it is back.', end_step_up_id = ? WHERE id = ?",
        [$to, $by, $to, $grant, $id],
    );
}

/** A confirmed holiday on a local date (today or later), as test set-up. */
function sclHoliday(string $date): string
{
    $a = test()->staff('Owner '.bin2hex(random_bytes(3)));
    $b = test()->staff('Owner '.bin2hex(random_bytes(3)));

    $id = (string) DB::scalar(
        "INSERT INTO sla.holidays (name_key, gregorian_date, eth_year, entered_by) VALUES ('sla.holiday.test', ?, 2019, ?) RETURNING id",
        [$date, $a],
    );
    DB::update('UPDATE sla.holidays SET confirmed_by = ?, confirmed_at = now() WHERE id = ?', [$b, $id]);

    return $id;
}

/** The error message of $callback, in its own savepoint; '' if none. */
function sclError(Closure $callback): string
{
    DB::beginTransaction();
    try {
        $callback();
    } catch (QueryException $e) {
        DB::rollBack();

        return $e->getMessage();
    }
    DB::rollBack();

    return '';
}

/** A Monday at least $days ahead, local. */
function sclMonday(int $days = 14): CarbonImmutable
{
    return CarbonImmutable::now(SCL_TZ)->startOfDay()->addDays($days)->next(CarbonImmutable::MONDAY);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Scl');
    $this->approver = $this->staff('Approver Scl');
});

describe('registration', function () {
    it('starts a 21-day resolution clock on the default policy (rule 1)', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        $clock = sclRunning($case, 'resolution');

        expect($clock->generation)->toBe(1)
            ->and(sclShow($clock->original_due_at))->toBe('2026-10-02 23:59:59')
            ->and($clock->due_at)->toBe($clock->original_due_at)
            ->and($clock->policy_version_id)->toBe(DB::scalar('SELECT sla.policy_version_for(NULL, false)'))
            ->and(DB::scalar('SELECT sla_policy_version_id FROM cases.cases WHERE id = ?', [$case]))->toBe($clock->policy_version_id)
            ->and(sclClocks($case))->toHaveCount(1);
    });

    it('gives an urgent case the urgent policy: 5 days', function () {
        $clock = sclRunning(sclCase(sclAt('2026-09-11 10:00'), true), 'resolution');

        expect(sclShow($clock->due_at))->toBe('2026-09-16 23:59:59');
    });

    it('puts the local midnight at 21:00 UTC (rule 11)', function () {
        expect(sclRunning(sclCase('2026-09-10T20:59:59Z'), 'resolution')->due_at)->toBe('2026-10-01T20:59:59Z')
            ->and(sclRunning(sclCase('2026-09-10T21:00:00Z'), 'resolution')->due_at)->toBe('2026-10-02T20:59:59Z');
    });

    it('keeps the policy version after the policy changes (rule 10)', function () {
        $before = sclCase(sclAt('2026-09-11 10:00'));
        $old = DB::scalar('SELECT sla.policy_version_for(NULL, false)');
        DB::insert(
            'INSERT INTO sla.sla_policy_versions (policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days, appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel, no_reply_days_without_channel, reopen_days, at_risk_pct, extension_max_days, extension_max_count)
             SELECT policy_id, 2, 3, 3, 10, 30, 14, 2, 14, 28, 90, 75, 21, 2 FROM sla.sla_policy_versions WHERE id = ?',
            [$old],
        );
        $after = sclCase(sclAt('2026-09-11 10:00'));
        sclMove($before, 'triage', sclAt('2026-09-12 10:00'));

        expect(sclRunning($before, 'resolution'))->policy_version_id->toBe($old)->and(sclShow(sclRunning($before, 'resolution')->due_at))->toBe('2026-10-02 23:59:59')
            ->and(sclShow(sclRunning($after, 'resolution')->due_at))->toBe('2026-09-21 23:59:59')
            ->and(fn () => DB::update('UPDATE cases.cases SET sla_policy_version_id = (SELECT sla.policy_version_for(NULL, false)) WHERE id = ?', [$before]))
            ->toThrow(QueryException::class, 'keeps its SLA policy version');
    });
});

describe('transitions', function () {
    it('starts the first-response clock at assignment and stops it at acceptance', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        sclMove($case, 'triage', sclAt('2026-09-11 11:00'));
        sclMove($case, 'assigned', sclAt('2026-09-11 12:00')); // a Friday: Mon, Tue, Wed

        expect(sclShow(sclRunning($case, 'first_response')->due_at))->toBe('2026-09-16 23:59:59');

        sclMove($case, 'investigation', sclAt('2026-09-17 09:00'));
        $first = sclClocks($case, 'first_response')[0];
        expect($first->stopped_at)->toBe(sclAt('2026-09-17 09:00'))->and($first->met_original)->toBeFalse()
            ->and(sclRunning($case, 'resolution')->generation)->toBe(1);
    });

    it('keeps the resolution deadline through a transfer and restarts the first-response clock (rule 2)', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        sclMove($case, 'triage', sclAt('2026-09-11 11:00'));
        sclMove($case, 'assigned', sclAt('2026-09-11 12:00'));
        $resolution = sclRunning($case, 'resolution')->due_at;

        sclMove($case, 'assigned', sclAt('2026-09-14 12:00'), transfer: true);

        $first = sclClocks($case, 'first_response');
        expect($first)->toHaveCount(2)
            ->and($first[0]->stopped_at)->toBe(sclAt('2026-09-14 12:00'))->and($first[0]->met_original)->toBeTrue()
            ->and($first[1]->generation)->toBe(2)->and($first[1]->started_at)->toBe(sclAt('2026-09-14 12:00'))
            ->and(sclShow($first[1]->due_at))->toBe('2026-09-17 23:59:59')
            ->and(sclRunning($case, 'resolution')->due_at)->toBe($resolution)
            ->and(sclClocks($case, 'resolution'))->toHaveCount(1);
    });

    it('stops the resolution clock at the decision, then runs the rating window and the appeal clock', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        sclMove($case, 'investigation', sclAt('2026-09-12 10:00'));
        sclMove($case, 'pending_approval', sclAt('2026-09-20 10:00'));
        sclMove($case, 'resolved', sclAt('2026-09-21 10:00'));

        expect(sclClocks($case, 'resolution')[0])->met_original->toBeTrue()->stopped_at->toBe(sclAt('2026-09-21 10:00'))
            ->and(sclShow(sclRunning($case, 'rating_window')->due_at))->toBe('2026-10-05 23:59:59');

        sclMove($case, 'appeal', sclAt('2026-09-25 10:00'));
        expect(sclClocks($case, 'rating_window')[0]->stopped_at)->toBe(sclAt('2026-09-25 10:00'))
            ->and(sclShow(sclRunning($case, 'appeal')->due_at))->toBe('2026-10-25 23:59:59');

        // T17: a new resolution clock, and a first-response clock.
        sclMove($case, 'assigned', sclAt('2026-10-01 10:00'));
        expect(sclClocks($case, 'appeal')[0]->met_original)->toBeTrue()
            ->and(sclRunning($case, 'resolution'))->generation->toBe(2)->started_at->toBe(sclAt('2026-10-01 10:00'))
            ->and(sclShow(sclRunning($case, 'resolution')->due_at))->toBe('2026-10-22 23:59:59')
            ->and(sclRunning($case, 'first_response')->generation)->toBe(1);

        sclMove($case, 'closed', sclAt('2026-10-02 10:00'));
        expect(array_filter(sclClocks($case), fn (object $k): bool => $k->stopped_at === null))->toBe([]);
    });

    it('starts a new resolution clock when a closed case is reopened (Q49)', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        sclMove($case, 'closed', sclAt('2026-09-12 10:00'));
        sclMove($case, 'investigation', sclAt('2026-09-20 10:00'));

        expect(sclRunning($case, 'resolution'))->generation->toBe(2)->started_at->toBe(sclAt('2026-09-20 10:00'))
            ->and(sclShow(sclRunning($case, 'resolution')->due_at))->toBe('2026-10-11 23:59:59');
    });

    it('marks a late decision as not met', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        sclMove($case, 'investigation', sclAt('2026-09-12 10:00'));
        sclMove($case, 'pending_approval', sclAt('2026-10-03 00:00'));
        sclMove($case, 'resolved', sclAt('2026-10-03 00:00'));

        expect(sclClocks($case, 'resolution')[0]->met_original)->toBeFalse();
    });

    it('never changes a stopped clock, and never moves a running one earlier', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        $running = sclRunning($case, 'resolution');
        sclMove($case, 'closed', sclAt('2026-09-12 10:00'));
        $stopped = sclClocks($case, 'resolution')[0];
        $other = sclRunning(sclCase(sclAt('2026-09-11 10:00')), 'resolution');

        expect(sclError(fn () => DB::update('UPDATE sla.case_clocks SET met_original = NOT met_original WHERE id = ?', [$stopped->id])))
            ->toContain('a stopped clock never changes')
            ->and(sclError(fn () => DB::update("UPDATE sla.case_clocks SET due_at = due_at - interval '1 day' WHERE id = ?", [$other->id])))
            ->toContain('only moves later')
            ->and(sclError(fn () => DB::update("UPDATE sla.case_clocks SET started_at = started_at + interval '1 hour' WHERE id = ?", [$other->id])))
            ->toContain('only moves later')
            ->and(sclError(fn () => DB::update('UPDATE sla.case_clocks SET extension_days = 2 WHERE id = ?', [$other->id])))
            ->toBe('')
            ->and(sclError(fn () => DB::delete('DELETE FROM sla.case_clocks WHERE id = ?', [$running->id])))
            ->toContain('never deleted');
    });
});

describe('pauses', function () {
    it('pauses the resolution clock while awaiting the citizen and on hold', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        sclMove($case, 'investigation', sclAt('2026-09-12 10:00'));
        sclMove($case, 'awaiting_citizen', sclAt('2026-09-14 10:00'));
        sclMove($case, 'investigation', sclAt('2026-09-14 13:10')); // 3 h 10 min: one more day (rule 3)

        expect(sclRunning($case, 'resolution'))->paused_seconds->toBe(11400)
            ->and(sclShow(sclRunning($case, 'resolution')->due_at))->toBe('2026-10-03 23:59:59');

        sclMove($case, 'on_hold', sclAt('2026-09-20 09:00'));
        sclMove($case, 'investigation', sclAt('2026-09-21 10:00')); // 25 h: two more days in all
        expect(sclShow(sclRunning($case, 'resolution')->due_at))->toBe('2026-10-04 23:59:59')
            ->and(DB::scalar('SELECT count(*) FROM sla.clock_pauses p JOIN sla.case_clocks k ON k.id = p.clock_id WHERE k.case_id = ?', [$case]))->toBe(2);
    });

    it('never pauses a clock in any other state: registered, triage, assigned, investigation, pending_approval, appeal', function () {
        // domain-model.md §1.8 rule 5: S5 and S6 and a declared shutdown only.
        $case = sclCase(sclAt('2026-09-11 10:00'));
        $due = sclRunning($case, 'resolution')->due_at;
        foreach ([
            ['triage', '2026-09-12 10:00', false],
            ['assigned', '2026-09-13 10:00', false],
            ['investigation', '2026-09-15 10:00', false],
            ['pending_approval', '2026-09-17 10:00', false],
            ['investigation', '2026-09-19 10:00', false],
            ['assigned', '2026-09-21 10:00', true],
            ['investigation', '2026-09-23 10:00', false],
        ] as [$state, $at, $transfer]) {
            sclMove($case, $state, sclAt($at), $transfer);
        }

        $resolution = sclRunning($case, 'resolution');
        expect($resolution->paused_seconds)->toBe(0)
            ->and($resolution->due_at)->toBe($due);

        sclMove($case, 'pending_approval', sclAt('2026-09-25 10:00'));
        sclMove($case, 'resolved', sclAt('2026-09-26 10:00'));
        sclMove($case, 'appeal', sclAt('2026-09-27 10:00'));
        $appeal = sclRunning($case, 'appeal');
        sclMove($case, 'appeal', sclAt('2026-10-10 10:00'));

        expect(sclRunning($case, 'appeal'))->paused_seconds->toBe(0)->due_at->toBe($appeal->due_at)
            ->and(array_sum(array_map(fn (object $k): int => $k->paused_seconds, sclClocks($case))))->toBe(0)
            ->and(DB::scalar('SELECT count(*) FROM sla.clock_pauses p JOIN sla.case_clocks k ON k.id = p.clock_id WHERE k.case_id = ?', [$case]))->toBe(0);
    });

    it('counts a shutdown during awaiting_citizen once (rule 4)', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        sclMove($case, 'investigation', sclAt('2026-09-12 10:00'));
        sclMove($case, 'awaiting_citizen', sclAt('2026-09-14 09:00'));
        sclShutdown(sclAt('2026-09-15 09:00'), sclAt('2026-09-17 09:00'));
        sclMove($case, 'investigation', sclAt('2026-09-16 09:00'));

        $clock = sclRunning($case, 'resolution');
        expect($clock->paused_seconds)->toBe(3 * 86400)
            ->and(sclShow($clock->due_at))->toBe('2026-10-05 23:59:59')
            ->and(DB::scalar("SELECT count(*) FROM sla.clock_pauses WHERE clock_id = ? AND cause = 'shutdown'", [$clock->id]))->toBe(1);
    });

    it('pauses every running clock during a shutdown, from a backdated start, and starts new clocks paused', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        sclMove($case, 'triage', sclAt('2026-09-11 11:00'));
        sclMove($case, 'assigned', sclAt('2026-09-11 12:00'));
        $shutdown = sclShutdown(sclAt('2026-09-11 18:00'));
        $later = sclCase(sclAt('2026-09-12 10:00'));

        sclEndShutdown($shutdown, null, sclAt('2026-09-12 18:00'));

        expect(sclRunning($case, 'resolution')->paused_seconds)->toBe(86400)
            ->and(sclShow(sclRunning($case, 'resolution')->due_at))->toBe('2026-10-03 23:59:59')
            ->and(sclRunning($case, 'first_response')->paused_seconds)->toBe(86400)
            ->and(sclShow(sclRunning($case, 'first_response')->due_at))->toBe('2026-09-17 23:59:59')
            ->and(sclRunning($later, 'resolution')->paused_seconds)->toBe(8 * 3600)
            ->and(sclShow(sclRunning($later, 'resolution')->due_at))->toBe('2026-10-04 23:59:59');
    });

    it('counts a backdated shutdown from its start, not from its declaration', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        $shutdown = sclShutdown(sclAt('2026-09-12 08:00'), null, sclAt('2026-09-13 08:00'));
        sclEndShutdown($shutdown, null, sclAt('2026-09-13 20:00'));

        expect(sclRunning($case, 'resolution')->paused_seconds)->toBe(36 * 3600)
            ->and(sclShow(sclRunning($case, 'resolution')->due_at))->toBe('2026-10-04 23:59:59');
    });

    it('closes a shutdown pause at the stop when a clock stops during the shutdown', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        sclShutdown(sclAt('2026-09-12 10:00'));
        sclMove($case, 'closed', sclAt('2026-09-14 10:00'));

        $clock = sclClocks($case, 'resolution')[0];
        expect($clock->paused_seconds)->toBe(2 * 86400)
            ->and(sclShow($clock->original_due_at))->toBe('2026-10-04 23:59:59')
            ->and(DB::scalar('SELECT to_at FROM sla.clock_pauses WHERE clock_id = ?', [$clock->id]))->not->toBeNull();
    });

    it('closes a running pause when its clock stops', function () {
        $case = sclCase(sclAt('2026-09-11 10:00'));
        sclMove($case, 'investigation', sclAt('2026-09-12 10:00'));
        sclMove($case, 'awaiting_citizen', sclAt('2026-09-14 10:00'));
        sclMove($case, 'closed', sclAt('2026-09-20 10:00'));

        expect(DB::scalar('SELECT count(*) FROM sla.clock_pauses p JOIN sla.case_clocks k ON k.id = p.clock_id WHERE k.case_id = ? AND p.to_at IS NULL', [$case]))->toBe(0)
            ->and(sclClocks($case, 'resolution')[0]->paused_seconds)->toBe(6 * 86400);
    });
});

describe('holidays', function () {
    it('move a running working-day deadline later, and never earlier again (rule 5)', function () {
        $monday = sclMonday();
        $case = sclCase($monday->setTime(9, 0)->utc()->toIso8601ZuluString());
        sclMove($case, 'triage', $monday->setTime(10, 0)->utc()->toIso8601ZuluString());
        sclMove($case, 'assigned', $monday->setTime(11, 0)->utc()->toIso8601ZuluString());
        $before = sclRunning($case, 'first_response')->due_at;
        expect(sclShow($before))->toBe($monday->addDays(3)->format('Y-m-d').' 23:59:59');

        $holiday = sclHoliday($monday->addDays(2)->toDateString());
        $moved = sclRunning($case, 'first_response')->due_at;
        expect(sclShow($moved))->toBe($monday->addDays(4)->format('Y-m-d').' 23:59:59');

        DB::update('UPDATE sla.holidays SET removed_by = entered_by, removed_at = now() WHERE id = ?', [$holiday]);
        expect(sclRunning($case, 'first_response')->due_at)->toBe($moved);
    });
});

describe('the SQL deadline', function () {
    it('ignores paused time before the clock started', function () {
        $sql = fn (string $paused) => DB::scalar("SELECT sla.deadline('2026-09-11T07:00:00Z', false, 21, ?::tstzmultirange) = sla.deadline('2026-09-11T07:00:00Z', false, 21, '{}')", [$paused]);

        expect($sql('{[2026-09-10T07:00:00Z,2026-09-11T07:00:00Z)}'))->toBeTrue()
            ->and($sql('{[2026-09-10T07:00:00Z,2026-09-11T08:00:00Z)}'))->toBeFalse()
            ->and(fn () => DB::scalar("SELECT sla.deadline(now(), false, 0, '{}')"))->toThrow(QueryException::class, 'at least one day');
    });

    it('agrees with DeadlineCalculator on random clocks, pauses and holidays', function () {
        mt_srand(123);
        $start = sclMonday(7);
        foreach ([3, 9, 10, 24, 40] as $offset) {
            sclHoliday($start->addDays($offset)->toDateString());
        }
        $holidays = app(HolidayDates::class)->between($start, $start->addDays(400));
        $calc = new DeadlineCalculator(SCL_TZ);

        foreach (range(1, 150) as $i) {
            $started = $start->addMinutes(mt_rand(0, 20 * 1440))->addSeconds(mt_rand(0, 59));
            $working = mt_rand(0, 1) === 1;
            $days = $working ? mt_rand(1, 10) : mt_rand(1, 30);
            $pauses = [];
            $ranges = [];
            foreach (range(1, mt_rand(0, 3)) as $_) {
                $from = $started->addMinutes(mt_rand(-600, 20 * 1440));
                $to = $from->addMinutes(mt_rand(0, 4 * 1440))->addSeconds(mt_rand(0, 59));
                $pauses[] = new Pause($from, $to);
                $ranges[] = '['.$from->utc()->toIso8601ZuluString().','.$to->utc()->toIso8601ZuluString().')';
            }

            $php = $calc->due($started, $working ? ClockUnit::WorkingDays : ClockUnit::CalendarDays, $days, $pauses, $holidays)->due;
            $sql = DB::scalar(
                "SELECT to_char(sla.deadline(?::timestamptz, ?, ?, ?::tstzmultirange) AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"')",
                [$started->utc()->toIso8601ZuluString(), $working, $days, '{'.implode(',', $ranges).'}'],
            );

            expect($sql)->toBe($php->toIso8601ZuluString(), "case {$i}");
        }
    });
});

describe('access', function () {
    it('shows staff the clocks of the cases they can see, and lets nobody write them', function () {
        sclCase(sclAt('2026-09-11 10:00'));
        $none = $this->staff('No Scope Scl');
        $regional = $this->staff('Regional Scl');
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$regional]);

        $count = fn (?string $staff, string $role = 'gms_staff') => $this->asRole($role, $staff, fn () => [
            DB::scalar('SELECT count(*) FROM sla.case_clocks'),
            DB::scalar('SELECT count(*) FROM sla.clock_pauses'),
        ]);

        expect($count($none))->toBe([0, 0])
            ->and($count($regional)[0])->toBe(1)
            ->and($count(null, 'gms_worker')[0])->toBe(1)
            ->and($this->isDenied(fn () => $this->asRole('gms_staff', $regional, fn () => DB::update('UPDATE sla.case_clocks SET extension_days = 1'))))->toBeTrue()
            ->and($this->isDenied(fn () => $this->asRole('gms_worker', null, fn () => DB::insert("INSERT INTO sla.clock_pauses (clock_id, cause, from_at) SELECT id, 'on_hold', now() FROM sla.case_clocks"))))->toBeTrue();
    });
});
