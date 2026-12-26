<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The audit chain (data-model.md §8; issue #76): verified nightly, anchored
// daily. Run by the scheduler on one server; a failure exits non-zero.
Schedule::command('gms:audit-verify')->dailyAt('01:10')->onOneServer();
Schedule::command('gms:audit-anchor')->dailyAt('01:40')->onOneServer();

// Evidence still pending its scan (issue #78): queued again every 15 minutes.
Schedule::command('gms:evidence-sweep')->everyFifteenMinutes()->onOneServer();

// Yearly audit partitions, made two years ahead (issue #80).
Schedule::command('gms:audit-partitions')->monthlyOn(1, '02:10')->onOneServer();

// The retention schedule (issue #84; data-model.md §9), after the anchor.
Schedule::command('gms:retention')->dailyAt('03:10')->onOneServer();

// Health checks (issue #102): run every five minutes; the scheduler and
// queue heartbeats every minute, so a stopped scheduler or worker shows.
Schedule::command('health:check')->everyFiveMinutes()->onOneServer();
Schedule::command('health:schedule-check-heartbeat')->everyMinute();
Schedule::command('health:queue-check-heartbeat')->everyMinute()->onOneServer();

// The escalation ladder (issue #127; sla-escalation.md §5).
Schedule::command('gms:sla-escalate')->everyFifteenMinutes()->onOneServer();

// Citizen notices (issue #148; notifications.md §7): every minute, on the
// sender, for the channels it enables.
Schedule::command('gms:notices-send')->everyMinute()->withoutOverlapping()->onOneServer();

// Information request reminders (issue #150): day 5 and day 10, checked
// every hour on the worker.
Schedule::command('gms:information-reminders')->hourly()->onOneServer();

// T15 when the rating window ends (issue #1171): resolved cases past it
// closed every 15 minutes on the worker.
Schedule::command('gms:close-unrated')->everyFifteenMinutes()->onOneServer();

// Staff alerts (issue #202; Q68, Q69): the due digests and immediate
// alerts queued every 15 minutes on the worker.
Schedule::command('gms:staff-alerts-queue')->everyFifteenMinutes()->onOneServer();

// Staff alerts (issue #204): sent every minute, on the sender, for the
// channels it enables.
Schedule::command('gms:staff-alerts-send')->everyMinute()->withoutOverlapping()->onOneServer();

// The executive dashboard's case facts (issue #246; Q91), rebuilt nightly
// on the worker, after the retention schedule.
Schedule::command('gms:analytics-refresh')->dailyAt('03:40')->onOneServer();

// Letters (issue #274; Q103): the due letters composed and issued every
// five minutes, on the worker.
Schedule::command('gms:letters-issue')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// AI suggestions (issue #301; Q111): undecided ones on closed or old cases
// counted as ignored, daily on the worker, so D15's rates settle.
Schedule::command('gms:ai-ignore-unanswered')->dailyAt('04:10')->onOneServer();

// Scheduled reports (issue #313; Q117): last month's runs built daily on
// the worker, an hour after the case facts are rebuilt.
Schedule::command('gms:reports-build')->dailyAt('04:40')->onOneServer();

// Retaliation check-ins (issue #327; Q124): the due ones asked daily on
// the worker; the notice itself waits for the sender's daytime hours.
Schedule::command('gms:retaliation-checkins')->dailyAt('05:10')->onOneServer();

// Open-data releases (issue #333; Q127): each complete month frozen once,
// daily on the worker, two hours after the case facts are rebuilt.
Schedule::command('gms:open-data-release')->dailyAt('05:40')->onOneServer();

// Hearing reminders (issue #352; Q136): the citizen reminded of a hearing
// within the 24 hours before it, checked every hour on the worker.
Schedule::command('gms:hearing-reminders')->hourly()->onOneServer();

// Rating reminders (issue #356; Q138): the citizen reminded, once per
// decision, that the rating window ends within 3 days; hourly on the worker.
Schedule::command('gms:rating-reminders')->hourly()->onOneServer();

// The opt-in receipt copies (issue #362; notifications.md §5.4): every
// minute, on the sender, for the channels it enables.
Schedule::command('gms:receipt-copies-send')->everyMinute()->withoutOverlapping()->onOneServer();

// New staff accounts' invitation links, e-mailed by the sender (ADR-0033;
// Q225; issue #795).
Schedule::command('gms:staff-invitations-send')->everyMinute()->withoutOverlapping()->onOneServer();

// Phone OTP codes (issue #372; notifications.md §9): sent every minute on
// the sender, by SMS; spent codes wiped and old ones deleted hourly on the
// worker.
Schedule::command('gms:otp-send')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('gms:otp-tidy')->hourly()->onOneServer();

// The mails of citizen accounts (ADR-0046; issue #1127): the code that
// confirms an address, the code that resets a password, the notice of a
// changed password. Sent every minute on the sender, by e-mail; gms:otp-tidy
// wipes and deletes the old ones.
Schedule::command('gms:account-mails-send')->everyMinute()->withoutOverlapping()->onOneServer();
// Citizen account sessions go 30 days after they end (issue #374; Q147).
Schedule::command('gms:account-sessions-tidy')->dailyAt('02:55')->onOneServer();

// Desk displays (issue #623; ADR-0030): receipts not taken in 10 minutes
// wiped and deleted a day later, unused displays retired; every ten minutes
// on the worker.
Schedule::command('gms:desk-displays-tidy')->everyTenMinutes()->onOneServer();

// The exclusion re-check (issue #665; threat model §6.8; Q188): every
// case's exclusions derived again nightly on the worker, after the audit
// anchor; any drift is repaired and audited.
Schedule::command('gms:exclusions-check')->dailyAt('02:25')->onOneServer();

// Which process runs which timed command (architecture.md §3.1, issue #613).
// Replies to text messages to the short code (ADR-0036 part b1; issue
// #1012): every minute, on the sender, while it sends SMS.
Schedule::command('gms:sms-replies-send')->everyMinute()->withoutOverlapping()->onOneServer();

// Call-backs asked for by text (ADR-0036 part c2; issue #1020; Q293): those
// older than 14 days are closed and their numbers wiped, daily on the worker.
Schedule::command('gms:call-backs-expire')->dailyAt('03:10')->onOneServer();

// Background jobs that gave up (issue #1081; Q300): kept 7 days, then
// removed nightly on the scheduler, which runs as gms_worker.
Schedule::command('queue:prune-failed', ['--hours' => 168])->dailyAt('03:25')->onOneServer();

// The sender and the scheduler each run `schedule:work` over this one list.
// Only the sender holds the notice channels and reads the contact key, so
// the four senders run only where GMS_SITE=sender, and everything else only
// where GMS_SITE=scheduler. Laravel checks these filters before it takes an
// onOneServer lock, so the scheduler never takes a sender's minute.
$senderCommands = ['gms:notices-send', 'gms:staff-alerts-send', 'gms:receipt-copies-send', 'gms:otp-send'];
$senderCommands[] = 'gms:staff-invitations-send';
$senderCommands[] = 'gms:sms-replies-send';
$senderCommands[] = 'gms:account-mails-send';
foreach (Schedule::events() as $event) {
    $forSender = in_array(Str::afterLast((string) $event->command, ' '), $senderCommands, true);
    $event->when(fn (): bool => config('gms.site') === ($forSender ? 'sender' : 'scheduler'));
}
