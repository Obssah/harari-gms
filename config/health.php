<?php

/* Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:config/health.php. Changes: results kept only in the cache store (Valkey, ADR-0004), not in a database table or on an `s3` disk; notifications off with no channels (the Slack, Teams and mail blocks removed; staff notices come with the admin panel); the Oh Dear endpoint, the Horizon and schedule heartbeat URLs and the secret token removed, so nothing is sent off the servers (ADR-0015). */

use Spatie\Health\ResultStores\CacheHealthResultStore;

return [

    /*
    | Where the latest results are kept (issue #102). The cache store is
    | Valkey in every deployed environment; history lives in the metrics
    | stack (ADR-0015), not here.
    */

    'result_stores' => [
        CacheHealthResultStore::class => [
            'store' => env('HEALTH_CACHE_STORE', env('CACHE_STORE', 'redis')),
        ],
    ],

    /*
    | No notifications from the package: no mail, Slack, Teams or other
    | outside channel. Failing checks reach staff in the admin panel.
    */

    'notifications' => [
        'enabled' => false,
        'notifications' => [],
        'throttle_notifications_for_minutes' => 60,
        'throttle_notifications_key' => 'health:latestNotificationSentAt:',
        'only_on_failure' => true,
    ],

    'oh_dear_endpoint' => [
        'enabled' => false,
    ],

    'horizon' => [
        'heartbeat_url' => null,
    ],

    'schedule' => [
        'heartbeat_url' => null,
    ],

    'theme' => 'light',

    'silence_health_queue_job' => true,

    'json_results_failure_status' => 200,

    /*
    | A check that does not apply here (ClamAV off the worker, "optimized"
    | in development) is skipped, not failing.
    */

    'treat_skipped_as_failure' => false,

    'secret_token' => null,

];
