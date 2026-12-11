<?php

use App\Actions\Health\ShowSystemHealth;
use App\Domain\Health\SystemHealthRefused;
use App\Models\StaffUser;
use App\Support\Health\HealthChecks;
use Illuminate\Support\Facades\DB;
use Spatie\Health\Checks\Checks\CacheCheck;
use Spatie\Health\Checks\Checks\DatabaseCheck;
use Spatie\Health\Checks\Checks\UsedDiskSpaceCheck;
use Spatie\Health\Checks\Result;
use Spatie\Health\ResultStores\ResultStore;

/*
| The system health page (D18; issue #283; staff-console-map.md §5; Q106).
| Synthetic staff and host names only.
*/

function shpStaff(string $name, ?string $role): StaffUser
{
    $id = test()->staff($name);
    if ($role !== null) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$id, $role, test()->granter, test()->approver],
        );
    }

    return StaffUser::query()->findOrFail($id);
}

/** @return array{checked_at: ?string, checks: list<array{name: string, status: string, summary: string}>, outbound: list<array{purpose: string, host: string, port: ?int, route: string, listed: ?bool}>} */
function shpShow(StaffUser $user): array
{
    return app(ShowSystemHealth::class)->handle($user);
}

/** The outbound list as purpose => [host, port, route, listed]. */
function shpOutbound(StaffUser $user): array
{
    $list = [];
    foreach (shpShow($user)['outbound'] as $d) {
        expect(array_keys($d))->toBe(['purpose', 'host', 'port', 'route', 'listed']);
        $list[$d['purpose']] = [$d['host'], $d['port'], $d['route'], $d['listed']];
    }

    return $list;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sys');
    $this->approver = $this->staff('Approver Sys');
    $this->admin = shpStaff('Admin Sys', 'administrator');
});

it('shows the administrator the latest result of each check in page order, and the others as not run', function () {
    app(ResultStore::class)->save(collect([
        Result::make()->failed()->shortSummary('92%')->check(UsedDiskSpaceCheck::new()->name('disk')),
        Result::make()->ok()->shortSummary('Ok')->check(DatabaseCheck::new()->name('database')),
        Result::make()->warning()->shortSummary('Slow')->check(CacheCheck::new()->name('cache')),
    ]));

    $page = shpShow($this->admin);

    expect($page['checked_at'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/')
        ->and(array_column($page['checks'], 'name'))->toBe(HealthChecks::NAMES)
        ->and(array_slice($page['checks'], 0, 3))->toBe([
            ['name' => 'database', 'status' => 'ok', 'summary' => 'Ok'],
            ['name' => 'cache', 'status' => 'warning', 'summary' => 'Slow'],
            ['name' => 'valkey', 'status' => 'not_run', 'summary' => ''],
        ])
        ->and($page['checks'][array_search('disk', HealthChecks::NAMES, true)])
        ->toBe(['name' => 'disk', 'status' => 'failed', 'summary' => '92%']);
});

it('shows no time and every check as not run before the first run', function () {
    $page = shpShow($this->admin);

    expect($page['checked_at'])->toBeNull()
        ->and(array_unique(array_column($page['checks'], 'status')))->toBe(['not_run'])
        ->and($page['checks'])->toHaveCount(count(HealthChecks::NAMES));
});

it('shows the page only to an administrator in force', function (string $who) {
    $user = match ($who) {
        'case officer' => shpStaff('Officer Sys', 'case_officer'),
        'auditor' => shpStaff('Auditor Sys', 'auditor'),
        'no role' => shpStaff('Nobody Sys', null),
        'ended administrator' => $this->admin,
        'disabled administrator' => $this->admin,
    };
    if ($who === 'ended administrator') {
        DB::update(
            "UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?",
            [$user->id],
        );
    }
    if ($who === 'disabled administrator') {
        DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = clock_timestamp() WHERE id = ?", [$user->id]);
    }

    expect(fn () => shpShow($user))->toThrow(SystemHealthRefused::class);
})->with(['case officer', 'auditor', 'no role', 'ended administrator', 'disabled administrator']);

it('lists every destination the configuration points to, and flags an outside host the egress proxy would refuse', function () {
    config([
        'database.connections.pgsql.host' => 'db.gms.internal',
        'database.connections.pgsql.port' => '5432',
        'queue.default' => 'redis',
        'database.redis.default.host' => 'valkey.gms.internal',
        'database.redis.default.port' => '6379',
        'gms.clamd' => 'tcp://scan.gms.internal:3310',
        'mail.default' => 'smtp',
        'mail.mailers.smtp.host' => 'relay.gms.internal',
        'mail.mailers.smtp.port' => 25,
        'gms.fayda.adapter' => 'esignet',
        'gms.fayda.issuer' => 'https://esignet.example.et/v1/esignet',
        'gms.egress_allowed_hosts' => ['sms.example.et'],
    ]);

    expect(shpOutbound($this->admin))->toBe([
        'database' => ['db.gms.internal', 5432, 'private_network', null],
        'valkey' => ['valkey.gms.internal', 6379, 'private_network', null],
        'malware_scanner' => ['scan.gms.internal', 3310, 'private_network', null],
        'mail_relay' => ['relay.gms.internal', 25, 'private_network', null],
        'fayda_esignet' => ['esignet.example.et', 443, 'egress_proxy', false],
    ]);

    config(['gms.egress_allowed_hosts' => ['sms.example.et', 'esignet.example.et'], 'gms.fayda.issuer' => 'https://ESIGNET.example.et:8443']);

    expect(shpOutbound($this->admin)['fayda_esignet'])->toBe(['ESIGNET.example.et', 8443, 'egress_proxy', true]);
});

it('leaves out what is not configured, and shows a local scanner socket without a host', function () {
    config([
        'database.connections.pgsql.host' => 'db.gms.internal',
        'database.connections.pgsql.port' => null,
        'queue.default' => 'sync', 'cache.default' => 'array', 'session.driver' => 'array',
        'gms.clamd' => 'unix:///run/clamav/clamd.sock',
        'mail.default' => 'log',
        'gms.fayda.adapter' => 'fake',
        'gms.fayda.issuer' => 'https://esignet.example.et',
    ]);

    expect(shpOutbound($this->admin))->toBe([
        'database' => ['db.gms.internal', null, 'private_network', null],
        'malware_scanner' => ['', null, 'local_socket', null],
    ]);

    // Only an SMTP mailer calls out: a mailer that keeps mail in memory makes no call, whatever host it carries.
    config([
        'gms.clamd' => '', 'gms.fayda.adapter' => 'esignet', 'gms.fayda.issuer' => '', 'cache.default' => 'redis', 'database.redis.default.host' => '',
        'mail.default' => 'array', 'mail.mailers.array' => ['transport' => 'array', 'host' => 'relay.gms.internal'],
    ]);

    expect(array_keys(shpOutbound($this->admin)))->toBe(['database']);
});

it('lists Valkey when the cache or the sessions use it', function (string $key) {
    config(['queue.default' => 'sync', 'cache.default' => 'array', 'session.driver' => 'array', $key => 'redis', 'database.redis.default.host' => 'valkey.gms.internal']);

    expect(shpOutbound($this->admin)['valkey'][0] ?? null)->toBe('valkey.gms.internal');
})->with(['cache.default', 'session.driver']);

it('reads the egress allow-list from the environment, trimmed and in lower case', function () {
    // As TestCase sets GMS_SITE: in all three places env() reads, since a .env file may already define it.
    $key = 'GMS_EGRESS_ALLOWED_HOSTS';
    $before = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
    $_ENV[$key] = $_SERVER[$key] = ' SMS.Example.et , ,esignet.example.et';
    putenv($key.'='.$_ENV[$key]);
    try {
        $config = require config_path('gms.php');
    } finally {
        [$env, $server, $process] = $before;
        if ($env === null) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $env;
        }
        if ($server === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $server;
        }
        putenv($process === false ? $key : $key.'='.$process);
    }

    expect($config['egress_allowed_hosts'])->toBe(['sms.example.et', 'esignet.example.et']);
});
