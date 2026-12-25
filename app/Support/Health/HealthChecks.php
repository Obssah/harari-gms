<?php

/* Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Domain/Health/HealthChecks.php. Changes: namespace App\Support\Health; adds the Valkey (redis) and ClamAV checks; the queue backlog covers the queues in gms.health.queues; drops the edge-cache check (Cloudflare), the mail check (until the notification design, #18) and the backups check (the backups issue); drops label(), statusLabel() and color() until the system-health page lands with the admin panel; adds the demo-staff check (ADR-0048). */

namespace App\Support\Health;

use App\Support\Health\Checks\AudioToolCheck;
use App\Support\Health\Checks\ClamdCheck;
use App\Support\Health\Checks\DemoStaffCheck;
use App\Support\Health\Checks\ErrorLogCheck;
use App\Support\Health\Checks\FailedJobsCheck;
use App\Support\Health\Checks\PdfToolCheck;
use App\Support\Health\Checks\QueueBacklogCheck;
use App\Support\Health\Checks\StorageSizeCheck;
use App\Support\Health\Checks\WalArchivingCheck;
use Spatie\Health\Checks\Checks\CacheCheck;
use Spatie\Health\Checks\Checks\DatabaseCheck;
use Spatie\Health\Checks\Checks\DebugModeCheck;
use Spatie\Health\Checks\Checks\OptimizedAppCheck;
use Spatie\Health\Checks\Checks\QueueCheck;
use Spatie\Health\Checks\Checks\RedisCheck;
use Spatie\Health\Checks\Checks\ScheduleCheck;
use Spatie\Health\Checks\Checks\UsedDiskSpaceCheck;
use Spatie\Health\Facades\Health;

/**
 * The GMS health checks (issue #102; ADR-0015). The scheduler runs them
 * every five minutes and keeps the latest results in the cache. `/up`
 * stays the plain "the application boots" check for the uptime monitor.
 */
final class HealthChecks
{
    /** Check names, in the order a health page shows them. */
    public const NAMES = [
        'database', 'cache', 'valkey', 'scheduler', 'queue', 'queue_backlog', 'failed_jobs',
        'malware_scanner', 'pdf_tool', 'audio_tool', 'wal_archiving', 'storage', 'disk', 'errors', 'debug_mode', 'optimized',
        'demo_staff',
    ];

    public static function register(): void
    {
        /** @var list<string> $queues */
        $queues = (array) config('gms.health.queues', ['default']);
        $quota = config('gms.health.storage_quota_mb');
        $clamd = (string) config('gms.clamd');

        Health::checks([
            DatabaseCheck::new()->name('database'),
            CacheCheck::new()->name('cache'),
            RedisCheck::new()->name('valkey')->if(in_array('redis', [config('queue.default'), config('cache.default')], true)),
            ScheduleCheck::new()->name('scheduler')->heartbeatMaxAgeInMinutes(5),
            QueueCheck::new()->name('queue')->onQueue($queues)->failWhenHealthJobTakesLongerThanMinutes(10),
            QueueBacklogCheck::new()->name('queue_backlog')->onQueues($queues),
            FailedJobsCheck::new()->name('failed_jobs'),
            ClamdCheck::new()->name('malware_scanner')->address($clamd)->if($clamd !== ''),
            PdfToolCheck::new()->name('pdf_tool')->binary(config()->string('gms.qpdf', 'qpdf'))->if($clamd !== ''),
            AudioToolCheck::new()->name('audio_tool')->binary(config()->string('gms.ffmpeg', 'ffmpeg'))->if($clamd !== ''),
            WalArchivingCheck::new()->name('wal_archiving')->required(app()->isProduction()),
            StorageSizeCheck::new()->name('storage')
                ->paths([storage_path('app'), storage_path('logs')])
                ->quotaMb(is_numeric($quota) ? (int) $quota : null),
            UsedDiskSpaceCheck::new()->name('disk')->warnWhenUsedSpaceIsAbovePercentage(85)->failWhenUsedSpaceIsAbovePercentage(95),
            ErrorLogCheck::new()->name('errors'),
            DebugModeCheck::new()->name('debug_mode'),
            // The config cache only: the checks run on the scheduler, which release.sh
            // gives a config cache but no routes, and no process caches events (#1085).
            OptimizedAppCheck::new()->name('optimized')->checkConfig()->unless(app()->environment('local', 'testing')),
            // Fails if a production installation holds demo staff (ADR-0048).
            DemoStaffCheck::new()->name('demo_staff'),
        ]);
    }
}
