<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;

/*
| Which process runs which timed command (architecture.md §3.1, #613). The
| sender and the scheduler run `schedule:work` over the same list; each must
| run only its own share, and nothing else may run any of it.
*/

const SPR_SENDER = ['gms:account-mails-send', 'gms:notices-send', 'gms:otp-send', 'gms:receipt-copies-send', 'gms:sms-replies-send', 'gms:staff-alerts-send', 'gms:staff-invitations-send'];

/** @return array<string, list<string>> the commands each process would run now */
function sprRuns(): array
{
    $runs = [];
    foreach (['sender', 'scheduler', 'worker', 'citizen', 'staff', ''] as $site) {
        config(['gms.site' => $site === '' ? null : $site]);
        $runs[$site] = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => $event->filtersPass(app()))
            ->map(fn (Event $event): string => Str::afterLast((string) $event->command, ' '))
            ->unique()->sort()->values()->all();
    }

    return $runs;
}

it('runs the senders only on the sender, and the rest only on the scheduler', function () {
    $all = collect(app(Schedule::class)->events())
        ->map(fn (Event $event): string => Str::afterLast((string) $event->command, ' '))
        ->unique()->sort()->values()->all();
    $runs = sprRuns();

    expect($runs['sender'])->toBe(SPR_SENDER)
        ->and($runs['scheduler'])->toBe(array_values(array_diff($all, SPR_SENDER)))
        ->and($runs['scheduler'])->toContain('gms:audit-verify', 'gms:sla-escalate', 'health:schedule-check-heartbeat')
        ->and(count($runs['scheduler']) + count(SPR_SENDER))->toBe(count($all));
    foreach (['worker', 'citizen', 'staff', ''] as $site) {
        expect($runs[$site])->toBe([], "a process with GMS_SITE={$site} runs nothing");
    }
});

it('skips a sender on the scheduler before taking its one-server lock', function () {
    config(['gms.site' => 'scheduler']);
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_ends_with((string) $event->command, ' gms:notices-send'));

    expect($event)->not->toBeNull()
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->filtersPass(app()))->toBeFalse();
});
