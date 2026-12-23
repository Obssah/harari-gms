<?php

/* Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:tests/Feature/Health/HealthChecksTest.php. Changes: results read from the cache store instead of a history table; failed jobs logged through a file failed-job store and the backlog read from a stand-in queue, since the GMS queue is Valkey; adds the ClamAV, error-log, configuration and schedule tests; drops the mail, notification and health-page tests (not in issue #102). */

use App\Support\Health\Checks\AudioToolCheck;
use App\Support\Health\Checks\ClamdCheck;
use App\Support\Health\Checks\ErrorLogCheck;
use App\Support\Health\Checks\FailedJobsCheck;
use App\Support\Health\Checks\PdfToolCheck;
use App\Support\Health\Checks\QueueBacklogCheck;
use App\Support\Health\Checks\StorageSizeCheck;
use App\Support\Health\Checks\WalArchivingCheck;
use App\Support\Health\HealthChecks;
use App\Support\Health\RecentErrors;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Failed\FileFailedJobProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Health\Checks\Checks\OptimizedAppCheck;
use Spatie\Health\Facades\Health;
use Spatie\Health\ResultStores\CacheHealthResultStore;
use Spatie\Health\ResultStores\ResultStore;

function healthTempDir(string $name): string
{
    $dir = sys_get_temp_dir().'/gms-health-'.$name.'-'.bin2hex(random_bytes(4));
    mkdir($dir, recursive: true);

    return $dir;
}

/**
 * A one-connection clamd stand-in: answers the first request with $reply.
 *
 * @return array{0: string, 1: resource}
 */
function fakeClamd(string $reply): array
{
    $socket = healthTempDir('clamd').'/clamd.sock';
    $script = '$s = stream_socket_server($argv[1]); $c = stream_socket_accept($s, 10); fread($c, 64); fwrite($c, base64_decode($argv[2])); fclose($c);';
    $process = proc_open([PHP_BINARY, '-r', $script, 'unix://'.$socket, base64_encode($reply)], [], $pipes);
    for ($i = 0; $i < 100 && ! file_exists($socket); $i++) {
        usleep(20_000);
    }

    return ['unix://'.$socket, $process];
}

it('registers the GMS checks by name', function () {
    expect(Health::registeredChecks()->map->getName()->all())->toBe(HealthChecks::NAMES);
});

it('runs the checks and keeps the latest results in the cache', function () {
    Artisan::call('health:check', ['--no-notification' => true]);

    $results = app(ResultStore::class)->latestResults();
    $status = fn (string $name): ?string => $results?->storedCheckResults->firstWhere('name', $name)?->status;

    expect($status('database'))->toBe('ok')
        ->and($status('cache'))->toBe('ok')
        ->and($status('scheduler'))->toBe('failed')
        ->and($status('malware_scanner'))->toBe('skipped')
        ->and($status('pdf_tool'))->toBe('skipped')
        ->and($status('audio_tool'))->toBe('skipped')
        ->and($status('valkey'))->toBe('skipped')
        ->and($status('optimized'))->toBe('skipped');
});

it('checks only the config cache, which every process has; routes are cached for the sites alone (#1085)', function () {
    Health::clearChecks();
    HealthChecks::register();
    $check = Health::registeredChecks()->first(fn ($c): bool => $c->getName() === 'optimized');

    expect($check)->toBeInstanceOf(OptimizedAppCheck::class)
        ->and($check->checks)->toBe([OptimizedAppCheck::CONFIG]);
});

it('runs the ClamAV check only where clamd is configured', function () {
    config(['gms.clamd' => 'unix:///nowhere/clamd.sock']);
    Health::clearChecks();
    HealthChecks::register();

    $check = Health::registeredChecks()->first(fn ($c): bool => $c->getName() === 'malware_scanner');

    expect($check->shouldRun())->toBeTrue()
        ->and($check->run()->status->value)->toBe('failed');
});

it('runs the qpdf check only on the worker host, with the configured program (Q197)', function () {
    config(['gms.clamd' => 'unix:///nowhere/clamd.sock', 'gms.qpdf' => '/nowhere/qpdf']);
    Health::clearChecks();
    HealthChecks::register();

    $check = Health::registeredChecks()->first(fn ($c): bool => $c->getName() === 'pdf_tool');

    expect($check->shouldRun())->toBeTrue()
        ->and($check->run())->status->value->toBe('failed')->getShortSummary()->toBe('missing');
});

it('tells whether qpdf runs and is new enough for the PDF safe copy (TM-6.2; Q197)', function () {
    $dir = healthTempDir('qpdf');
    $fake = function (string $name, string $body) use ($dir): string {
        file_put_contents("{$dir}/{$name}", "#!/bin/sh\n{$body}\n");
        chmod("{$dir}/{$name}", 0755);

        return "{$dir}/{$name}";
    };

    $installed = PdfToolCheck::new()->run();
    $old = PdfToolCheck::new()->binary($fake('old', "echo 'qpdf version 10.6.3'"))->run();
    $broken = PdfToolCheck::new()->binary($fake('broken', "echo 'qpdf version 11.9.0'; exit 2"))->run();
    $other = PdfToolCheck::new()->binary($fake('other', "echo 'something else 12.0.0'"))->run();

    expect($installed->status->value)->toBe('ok')
        ->and($installed->getShortSummary())->toMatch('/^\d+\.\d+\.\d+$/')
        ->and($old)->status->value->toBe('failed')->getShortSummary()->toBe('10.6.3')
        ->and($old->getNotificationMessage())->toBe('qpdf 10.6.3 is older than 11.0, so every PDF keeps the original only.')
        ->and($broken)->status->value->toBe('failed')->getShortSummary()->toBe('missing')
        ->and($other)->status->value->toBe('failed')->getShortSummary()->toBe('missing')
        ->and(PdfToolCheck::new()->binary("{$dir}/none")->run())->status->value->toBe('failed')->getShortSummary()->toBe('missing');
});

it('counts failed jobs through the failed-job store', function () {
    $failer = new FileFailedJobProvider(healthTempDir('failed').'/failed-jobs.json');
    app()->instance('queue.failer', $failer);
    $fail = fn (int $count) => collect(range(1, $count))->each(fn () => $failer->log('redis', 'default', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException('Sample failure')));

    expect(FailedJobsCheck::new()->run()->status->value)->toBe('ok');

    $fail(2);
    expect(FailedJobsCheck::new()->run()->status->value)->toBe('warning');

    $fail(8);
    expect(FailedJobsCheck::new()->run())->status->value->toBe('failed')
        ->and(FailedJobsCheck::new()->run()->getShortSummary())->toBe('10');
});

it('notices jobs that wait too long, across the queues', function (int $minutes, string $expected) {
    $queue = Mockery::mock(QueueContract::class);
    $queue->shouldReceive('pendingSize')->with('default')->andReturn(3);
    $queue->shouldReceive('pendingSize')->with('evidence-scan')->andReturn(2);
    $queue->shouldReceive('creationTimeOfOldestPendingJob')->with('default')->andReturn(now()->subMinute()->getTimestamp());
    $queue->shouldReceive('creationTimeOfOldestPendingJob')->with('evidence-scan')->andReturn(now()->subMinutes($minutes)->getTimestamp());
    Queue::shouldReceive('connection')->andReturn($queue);

    $result = QueueBacklogCheck::new()->onQueues(['default', 'evidence-scan'])->run();

    expect($result->status->value)->toBe($expected)
        ->and($result->meta)->toBe(['waiting' => 5, 'oldest_minutes' => max(1, $minutes)]);
})->with([
    'two minutes' => [2, 'ok'],
    'twenty minutes' => [20, 'warning'],
    'ninety minutes' => [90, 'failed'],
]);

it('is fine with empty queues', function () {
    $queue = Mockery::mock(QueueContract::class);
    $queue->shouldReceive('pendingSize')->andReturn(0);
    $queue->shouldReceive('creationTimeOfOldestPendingJob')->andReturn(null);
    Queue::shouldReceive('connection')->andReturn($queue);

    expect(QueueBacklogCheck::new()->run())->status->value->toBe('ok')->getShortSummary()->toBe('0 / 0 min');
});

it('measures the application files against the quota', function () {
    $dir = healthTempDir('storage');
    mkdir("{$dir}/nested");
    file_put_contents("{$dir}/nested/sample.bin", str_repeat('x', 2 * 1024 * 1024));

    $check = StorageSizeCheck::new()->paths([$dir, "{$dir}/missing"]);
    expect($check->run()->getShortSummary())->toBe('2 MB')
        ->and($check->quotaMb(10)->run()->status->value)->toBe('ok')
        ->and($check->quotaMb(2)->run()->status->value)->toBe('failed');
});

it('counts the errors of the last day and shows them without addresses or context', function () {
    $dir = healthTempDir('logs');
    $old = now()->subDays(2)->format('Y-m-d H:i:s');
    $recent = now()->subHour()->format('Y-m-d H:i:s');
    file_put_contents("{$dir}/laravel.log", implode("\n", [
        "[{$old}] testing.ERROR: An old failure",
        "[{$recent}] testing.INFO: Not an error",
        "[{$recent}] testing.ERROR: Request from 196.188.12.4 and 2001:db8::7 failed {\"case\":\"sample\"}",
        '#0 a stack frame',
        "[{$recent}] testing.CRITICAL: Database gone",
    ]));

    $errors = RecentErrors::read(10, now()->subDay(), $dir);

    expect(ErrorLogCheck::new()->directory($dir)->run())->status->value->toBe('warning')->getShortSummary()->toBe('2')
        ->and(ErrorLogCheck::new()->directory($dir)->failWhenAtLeast(2)->run()->status->value)->toBe('failed')
        ->and(array_column($errors, 'message'))->toContain('Request from [address] and [address] failed', 'Database gone')
        ->and(json_encode($errors))->not->toContain('196.188')->not->toContain('sample');
});

it('masks addresses and nothing else', function (string $message, string $masked) {
    expect(RecentErrors::maskAddresses($message))->toBe($masked);
})->with([
    ['from 196.188.12.4 at 10:30:45', 'from [address] at 10:30:45'],
    ['from 10.0.0.1.', 'from [address].'],
    ['peer 2001:db8::1 said', 'peer [address] said'],
    ['loopback ::1', 'loopback [address]'],
    ['mapped ::ffff:10.0.0.1', 'mapped [address]'],
    ['version 1.2.3 and 999.1.1.1', 'version 1.2.3 and 999.1.1.1'],
    ['at 12:30:45', 'at 12:30:45'],
]);

it('gets PONG from clamd', function () {
    [$address, $process] = fakeClamd("PONG\0");

    $result = ClamdCheck::new()->address($address)->run();
    proc_close($process);

    expect($result->status->value)->toBe('ok');
});

it('fails when clamd answers something else or cannot be reached', function () {
    [$address, $process] = fakeClamd("UNKNOWN COMMAND\0");

    $wrong = ClamdCheck::new()->address($address)->timeoutSeconds(2)->run();
    proc_close($process);

    expect($wrong->status->value)->toBe('failed')
        ->and(ClamdCheck::new()->address('unix:///nowhere/clamd.sock')->run()->status->value)->toBe('failed');
});

it('sends nothing off the servers', function () {
    expect(config('health.notifications.enabled'))->toBeFalse()
        ->and(config('health.notifications.notifications'))->toBe([])
        ->and(config('health.oh_dear_endpoint.enabled'))->toBeFalse()
        ->and(config('health.schedule.heartbeat_url'))->toBeNull()
        ->and(config('health.horizon.heartbeat_url'))->toBeNull()
        ->and(array_keys(config('health.result_stores')))->toBe([CacheHealthResultStore::class]);
});

it('runs the checks and the heartbeats from the scheduler', function () {
    $commands = collect(app(Schedule::class)->events())->map(fn ($event): string => (string) $event->command);

    foreach (['health:check' => '*/5 * * * *', 'health:schedule-check-heartbeat' => '* * * * *', 'health:queue-check-heartbeat' => '* * * * *'] as $command => $cron) {
        $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_ends_with((string) $e->command, "'artisan' {$command}") || str_ends_with((string) $e->command, "artisan {$command}"));
        expect($event)->not->toBeNull("{$command} is scheduled")
            ->and($event->expression)->toBe($cron);
    }

    expect($commands)->not->toBeEmpty();
});

it('judges WAL archiving from pg_stat_archiver (ADR-0025)', function (array $stats, bool $required, string $status, string $summary) {
    $now = CarbonImmutable::parse('2026-12-10 12:00:00');
    $at = fn (?int $minutesAgo): ?CarbonImmutable => $minutesAgo === null ? null : $now->subMinutes($minutesAgo);

    $result = WalArchivingCheck::evaluate([
        'mode' => $stats[0],
        'archived' => $stats[1] === null ? 0 : 5,
        'last_archived' => $at($stats[1]),
        'failed' => $stats[2] === null ? 0 : 1,
        'last_failed' => $at($stats[2]),
    ], $required, 60, $now);

    expect($result->status->value)->toBe($status)
        ->and($result->getShortSummary())->toBe($summary);
})->with([
    'off where not required' => [['off', null, null], false, 'ok', 'off'],
    'off in production' => [['off', null, null], true, 'failed', 'off'],
    'archived recently' => [['on', 3, null], true, 'ok', '3 min ago'],
    'an old failure, archived since' => [['on', 3, 10], true, 'ok', '3 min ago'],
    'failing since the last success' => [['on', 30, 2], true, 'failed', 'failing'],
    'never archived, failing' => [['on', null, 2], true, 'failed', 'failing'],
    'never archived yet' => [['always', null, null], true, 'warning', 'nothing yet'],
    'quiet for too long' => [['on', 90, null], true, 'warning', '90 min ago'],
]);

it('reads the archiver of the database it runs against', function () {
    $mode = DB::selectOne("SELECT current_setting('archive_mode') AS mode")->mode;
    $result = WalArchivingCheck::new()->run();

    expect($result->meta['mode'])->toBe($mode)
        ->and($mode !== 'off' || $result->status->value === 'ok')->toBeTrue()
        ->and($mode !== 'off' || WalArchivingCheck::new()->required()->run()->status->value === 'failed')->toBeTrue();
});

it('tells whether FFmpeg runs with the libopus encoder, on the worker host only (ADR-0038; issue #968)', function () {
    $dir = healthTempDir('ffmpeg');
    $fake = function (string $name, string $body) use ($dir): string {
        file_put_contents("{$dir}/{$name}", "#!/bin/sh\n{$body}\n");
        chmod("{$dir}/{$name}", 0755);

        return "{$dir}/{$name}";
    };

    $installed = AudioToolCheck::new()->run();
    $noOpus = AudioToolCheck::new()->binary($fake('no-opus', "echo ' A....D aac   AAC (Advanced Audio Coding)'"))->run();
    $broken = AudioToolCheck::new()->binary($fake('broken', "echo ' A....D libopus  libopus Opus'; exit 1"))->run();

    expect($installed)->status->value->toBe('ok')->getShortSummary()->toBe('libopus')
        ->and($noOpus)->status->value->toBe('failed')->getShortSummary()->toBe('no libopus')
        ->and($noOpus->getNotificationMessage())->toBe('FFmpeg has no libopus encoder, so sound files and voice notes stay pending.')
        ->and($broken)->status->value->toBe('failed')->getShortSummary()->toBe('missing')
        ->and(AudioToolCheck::new()->binary("{$dir}/none")->run())->status->value->toBe('failed')->getShortSummary()->toBe('missing');

    config(['gms.clamd' => '', 'gms.ffmpeg' => '/nowhere/ffmpeg']);
    Health::clearChecks();
    HealthChecks::register();
    expect(Health::registeredChecks()->first(fn ($c): bool => $c->getName() === 'audio_tool')->shouldRun())->toBeFalse();

    config(['gms.clamd' => 'unix:///nowhere/clamd.sock']);
    Health::clearChecks();
    HealthChecks::register();
    $check = Health::registeredChecks()->first(fn ($c): bool => $c->getName() === 'audio_tool');
    expect($check->shouldRun())->toBeTrue()
        ->and($check->run())->status->value->toBe('failed')->getShortSummary()->toBe('missing');
});
