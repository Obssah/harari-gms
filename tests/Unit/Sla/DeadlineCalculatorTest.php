<?php

use App\Domain\Sla\ClockUnit;
use App\Domain\Sla\DeadlineCalculator;
use App\Domain\Sla\Pause;
use App\Domain\Sla\SlaHealth;
use Carbon\CarbonImmutable;

/*
 * SLA design §9: the rules that become tests. Times are written in local
 * Addis Ababa time (UTC+3) unless they end in Z.
 */

function slaLocal(string $time): CarbonImmutable
{
    return CarbonImmutable::parse($time, 'Africa/Addis_Ababa')->utc();
}

function slaCalc(): DeadlineCalculator
{
    return new DeadlineCalculator('Africa/Addis_Ababa');
}

function slaShow(CarbonImmutable $instant): string
{
    return $instant->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i:s');
}

it('gives 21 calendar days ending 23:59:59 local, day 1 being the next day (rule 1)', function () {
    $deadline = slaCalc()->due(slaLocal('2026-09-11 10:00'), ClockUnit::CalendarDays, 21);

    expect(slaShow($deadline->due))->toBe('2026-10-02 23:59:59')
        ->and($deadline->due->toIso8601ZuluString())->toBe('2026-10-02T20:59:59Z')
        ->and($deadline->base->equalTo($deadline->due))->toBeTrue()
        ->and($deadline->pausedSeconds)->toBe(0);
});

it('moves a calendar deadline to the end of a later local day for any pause (rule 3)', function (int $minutes, string $expected) {
    $start = slaLocal('2026-09-11 10:00');
    $pause = new Pause(slaLocal('2026-09-15 08:00'), slaLocal('2026-09-15 08:00')->addMinutes($minutes));

    $deadline = slaCalc()->due($start, ClockUnit::CalendarDays, 21, [$pause]);

    expect(slaShow($deadline->due))->toBe($expected)
        ->and($deadline->pausedSeconds)->toBe($minutes * 60);
})->with([
    'one minute' => [1, '2026-10-03 23:59:59'],
    '3 h 10 min' => [190, '2026-10-03 23:59:59'],
    'exactly 24 h' => [1440, '2026-10-03 23:59:59'],
    '25 h' => [1500, '2026-10-04 23:59:59'],
]);

it('counts overlapping pauses once (rule 4)', function () {
    $start = slaLocal('2026-09-11 10:00');
    $awaiting = new Pause(slaLocal('2026-09-14 09:00'), slaLocal('2026-09-16 09:00'));
    $shutdown = new Pause(slaLocal('2026-09-15 09:00'), slaLocal('2026-09-17 09:00'));
    $inside = new Pause(slaLocal('2026-09-15 12:00'), slaLocal('2026-09-15 13:00'));

    $deadline = slaCalc()->due($start, ClockUnit::CalendarDays, 21, [$shutdown, $awaiting, $inside]);

    expect($deadline->pausedSeconds)->toBe(3 * 86400)
        ->and(slaShow($deadline->due))->toBe('2026-10-05 23:59:59');
});

it('ignores paused time before the clock started', function () {
    $start = slaLocal('2026-09-11 10:00');
    $pause = new Pause(slaLocal('2026-09-10 10:00'), slaLocal('2026-09-11 10:00'));

    expect(slaCalc()->due($start, ClockUnit::CalendarDays, 21, [$pause])->pausedSeconds)->toBe(0);
});

it('counts a running pause up to now', function () {
    $start = slaLocal('2026-09-11 10:00');
    $pause = new Pause(slaLocal('2026-09-12 10:00'));

    $deadline = slaCalc()->due($start, ClockUnit::CalendarDays, 21, [$pause], [], slaLocal('2026-09-12 12:00'));

    expect($deadline->pausedSeconds)->toBe(7200)
        ->and(slaShow($deadline->due))->toBe('2026-10-03 23:59:59');
    expect(fn () => slaCalc()->due($start, ClockUnit::CalendarDays, 21, [$pause]))
        ->toThrow(InvalidArgumentException::class);
});

it('counts working days Monday to Friday, ending on the last working day', function () {
    // Friday 2026-09-11 → Mon 14, Tue 15, Wed 16.
    $deadline = slaCalc()->due(slaLocal('2026-09-11 10:00'), ClockUnit::WorkingDays, 3);

    expect(slaShow($deadline->due))->toBe('2026-09-16 23:59:59');
});

it('starts a working-day clock filed at the weekend on the Monday', function () {
    $deadline = slaCalc()->due(slaLocal('2026-09-12 10:00'), ClockUnit::WorkingDays, 1);

    expect(slaShow($deadline->due))->toBe('2026-09-14 23:59:59');
});

it('moves a working-day deadline later when a holiday falls inside it (rule 5)', function () {
    $start = slaLocal('2026-09-11 10:00');
    $without = slaCalc()->due($start, ClockUnit::WorkingDays, 3);
    $with = slaCalc()->due($start, ClockUnit::WorkingDays, 3, [], ['2026-09-15']);

    expect(slaShow($with->due))->toBe('2026-09-17 23:59:59')
        ->and($with->due->greaterThan($without->due))->toBeTrue();
});

it('never shows a deadline earlier than one already shown (rule 5)', function () {
    $start = slaLocal('2026-09-11 10:00');
    $shown = slaCalc()->due($start, ClockUnit::WorkingDays, 3, [], ['2026-09-15'])->due;

    $afterDeleting = slaCalc()->due($start, ClockUnit::WorkingDays, 3);

    expect($afterDeleting->notBefore($shown)->equalTo($shown))->toBeTrue()
        ->and($afterDeleting->notBefore(null)->equalTo($afterDeleting->due))->toBeTrue()
        ->and($afterDeleting->notBefore(slaLocal('2026-09-01'))->equalTo($afterDeleting->due))->toBeTrue();
});

it('moves a working-day deadline by the working days a pause covered, rounded up', function (string $from, string $to, string $expected, array $holidays = []) {
    $start = slaLocal('2026-09-11 10:00');
    $deadline = slaCalc()->due($start, ClockUnit::WorkingDays, 3, [new Pause(slaLocal($from), slaLocal($to))], $holidays);

    expect(slaShow($deadline->due))->toBe($expected);
})->with([
    'two hours on a Monday adds one day' => ['2026-09-14 10:00', '2026-09-14 12:00', '2026-09-17 23:59:59'],
    'a weekend pause adds nothing' => ['2026-09-12 00:00', '2026-09-14 00:00', '2026-09-16 23:59:59'],
    'Friday noon to Tuesday noon adds two days' => ['2026-09-11 12:00', '2026-09-15 12:00', '2026-09-18 23:59:59'],
    'a pause on a holiday adds nothing' => ['2026-09-14 00:00', '2026-09-15 00:00', '2026-09-17 23:59:59', ['2026-09-14']],
]);

it('puts the local midnight at 21:00 UTC (rule 11)', function () {
    $calc = slaCalc();
    $before = $calc->due(CarbonImmutable::parse('2026-09-10T20:59:59Z'), ClockUnit::CalendarDays, 21);
    $after = $calc->due(CarbonImmutable::parse('2026-09-10T21:00:00Z'), ClockUnit::CalendarDays, 21);

    expect($before->due->toIso8601ZuluString())->toBe('2026-10-01T20:59:59Z')
        ->and($after->due->toIso8601ZuluString())->toBe('2026-10-02T20:59:59Z');

    // Friday 20:59 UTC is still Friday locally; 21:00 UTC is Saturday.
    $friday = $calc->due(CarbonImmutable::parse('2026-09-11T20:59:00Z'), ClockUnit::WorkingDays, 1);
    $saturday = $calc->due(CarbonImmutable::parse('2026-09-11T21:00:00Z'), ClockUnit::WorkingDays, 1);
    expect($friday->due->toIso8601ZuluString())->toBe('2026-09-14T20:59:59Z')
        ->and($saturday->due->toIso8601ZuluString())->toBe('2026-09-14T20:59:59Z');

    // A Monday holiday, given as a local date, starts at Sunday 21:00 UTC.
    $holiday = $calc->due(CarbonImmutable::parse('2026-09-11T21:00:00Z'), ClockUnit::WorkingDays, 1, [], ['2026-09-14']);
    expect($holiday->due->toIso8601ZuluString())->toBe('2026-09-15T20:59:59Z');
});

it('treats a pause crossing 21:00 UTC as crossing local midnight', function () {
    $start = CarbonImmutable::parse('2026-09-11T07:00:00Z');
    $pause = new Pause(CarbonImmutable::parse('2026-10-02T20:59:00Z'), CarbonImmutable::parse('2026-10-02T21:00:00Z'));

    $deadline = slaCalc()->due($start, ClockUnit::CalendarDays, 21, [$pause]);

    expect($deadline->pausedSeconds)->toBe(60)
        ->and($deadline->due->toIso8601ZuluString())->toBe('2026-10-03T20:59:59Z');
});

it('refuses a clock of no days and a pause that ends before it starts', function () {
    expect(fn () => slaCalc()->due(slaLocal('2026-09-11 10:00'), ClockUnit::CalendarDays, 0))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Pause(slaLocal('2026-09-12'), slaLocal('2026-09-11')))
        ->toThrow(InvalidArgumentException::class);
});

it('uses the configured time zone by default', function () {
    config(['gms.timezone' => 'Africa/Addis_Ababa']);

    expect((new DeadlineCalculator)->due(slaLocal('2026-09-11 10:00'), ClockUnit::CalendarDays, 21)->due->toIso8601ZuluString())
        ->toBe('2026-10-02T20:59:59Z');
});

it('reports SLA health at 75 % and 100 % of the allowed time', function () {
    $start = slaLocal('2026-09-11 00:00');
    $deadline = slaCalc()->due($start, ClockUnit::CalendarDays, 3); // allowed: to 2026-09-14 23:59:59
    $allowed = $deadline->base->getTimestamp() - $start->getTimestamp();
    $at = fn (float $share) => $start->addSeconds((int) ceil($allowed * $share));

    expect(SlaHealth::of($start, $deadline, $at(0.5)))->toBe(SlaHealth::OnTrack)
        ->and(SlaHealth::of($start, $deadline, $at(0.75)))->toBe(SlaHealth::AtRisk)
        ->and(SlaHealth::of($start, $deadline, $deadline->due))->toBe(SlaHealth::AtRisk)
        ->and(SlaHealth::of($start, $deadline, $deadline->due->addSecond()))->toBe(SlaHealth::Breached);
});

it('leaves paused time out of SLA health', function () {
    $start = slaLocal('2026-09-11 00:00');
    $pause = new Pause(slaLocal('2026-09-11 00:00'), slaLocal('2026-09-13 00:00'));
    $deadline = slaCalc()->due($start, ClockUnit::CalendarDays, 3, [$pause]);
    $now = slaLocal('2026-09-14 00:00'); // three days in, two of them paused

    expect(SlaHealth::of($start, $deadline, $now, [$pause]))->toBe(SlaHealth::OnTrack)
        ->and(SlaHealth::of($start, $deadline, $now))->toBe(SlaHealth::AtRisk);
});
