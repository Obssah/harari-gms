<?php

use Symfony\Component\Process\Process;

/*
| The release scripts (port-list.md part 8; ADR-0024), run for real against a
| server layout in a temporary folder. A stub stands in for php: it writes
| down each artisan command with the process settings it ran under.
*/

const DRL_PROCESSES = ['citizen', 'staff', 'worker', 'sender', 'scheduler'];

const DRL_FIRST = '20261213T100000Z-aaaaaaa';

const DRL_SECOND = '20261213T110000Z-bbbbbbb';

const DRL_THIRD = '20261213T120000Z-ccccccc';

function drlRepo(): string
{
    return dirname(__DIR__, 2);
}

/** A server set up as scripts/deploy/README.md says, with a stub php. */
function drlServer(string $deploySettings = ''): string
{
    $base = sys_get_temp_dir().'/gms-drl-'.bin2hex(random_bytes(6));
    mkdir($base.'/shared/env', 0700, true);
    mkdir($base.'/bin');

    foreach ([...DRL_PROCESSES, 'migrator'] as $process) {
        drlWrite($base."/shared/env/{$process}.env", "# {$process}\nGMS_SITE={$process}\nDB_USERNAME=\"gms_{$process}\"\n");
    }
    drlWrite($base.'/shared/env/deploy.env', $deploySettings !== '' ? $deploySettings : implode("\n", [
        "GMS_BACKUP_CMD='echo backup >> \"\$DRL_LOG\"'",
        "GMS_RELOAD_CMD='echo reload >> \"\$DRL_LOG\"'",
        '',
    ]));

    file_put_contents($base.'/bin/php', <<<'BASH'
        #!/usr/bin/env bash
        echo "$2 site=${GMS_SITE:-} db=${DB_USERNAME:-} config=${APP_CONFIG_CACHE:-} routes=${APP_ROUTES_CACHE:-} in=$(basename "$PWD")" >> "$DRL_LOG"
        if [ "${DRL_FAIL:-}" = "$2 ${GMS_SITE:-}" ] || [ "${DRL_FAIL:-}" = "$2" ]; then exit 3; fi
        case "$2" in
            config:cache) touch "$APP_CONFIG_CACHE" ;;
            route:cache) touch "$APP_ROUTES_CACHE" ;;
        esac
        BASH);
    chmod($base.'/bin/php', 0755);

    return $base;
}

function drlWrite(string $path, string $content, int $mode = 0600): void
{
    file_put_contents($path, $content);
    chmod($path, $mode);
}

/** A built release, as the runner copies it. */
function drlRelease(string $base, string $name): string
{
    $release = "{$base}/releases/{$name}";
    foreach (['bootstrap/cache', 'vendor', 'storage/app', 'scripts/deploy'] as $folder) {
        if (! is_dir("{$release}/{$folder}")) {
            mkdir("{$release}/{$folder}", 0755, true);
        }
    }
    file_put_contents("{$release}/artisan", "<?php\n");
    file_put_contents("{$release}/vendor/autoload.php", "<?php\n");
    file_put_contents("{$release}/REVISION", substr($name, -7)."\n");
    foreach (['lib.sh', 'release.sh', 'rollback.sh'] as $script) {
        copy(drlRepo()."/scripts/deploy/{$script}", "{$release}/scripts/deploy/{$script}");
        chmod("{$release}/scripts/deploy/{$script}", 0755);
    }

    return $release;
}

/**
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 * @return array{0: int, 1: string}
 */
function drlRun(string $base, string $script, array $arguments = [], array $env = []): array
{
    $process = new Process(['bash', $script, ...$arguments], $base, [
        'GMS_DEPLOY_BASE' => $base,
        'PHP_BIN' => $base.'/bin/php',
        'DRL_LOG' => $base.'/log',
        ...$env,
    ]);
    $process->run();

    return [(int) $process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

/** @return array{0: int, 1: string} */
function drlShip(string $base, string $name, array $env = []): array
{
    drlRelease($base, $name);

    return drlRun($base, "{$base}/releases/{$name}/scripts/deploy/release.sh", [$name], $env);
}

/** @return list<string> */
function drlLog(string $base): array
{
    return is_file($base.'/log') ? file($base.'/log', FILE_IGNORE_NEW_LINES) ?: [] : [];
}

function drlCurrent(string $base): ?string
{
    return is_link($base.'/current') ? basename((string) readlink($base.'/current')) : null;
}

function drlForget(string $base): void
{
    (new Process(['rm', '-rf', $base]))->run();
}

it('makes a first release live in order: caches, backup, migrations, switch, reload', function () {
    $base = drlServer();
    [$status, $output] = drlShip($base, DRL_FIRST);

    $expected = [];
    foreach (DRL_PROCESSES as $process) {
        $expected[] = "config:cache site={$process} db=gms_{$process} config=bootstrap/cache/config-{$process}.php routes=bootstrap/cache/routes-{$process}.php in=".DRL_FIRST;
        if (in_array($process, ['citizen', 'staff'], true)) {
            $expected[] = "route:cache site={$process} db=gms_{$process} config=bootstrap/cache/config-{$process}.php routes=bootstrap/cache/routes-{$process}.php in=".DRL_FIRST;
        }
    }
    $expected[] = 'backup';
    $expected[] = 'migrate site=migrator db=gms_migrator config=bootstrap/cache/no-config-cache-for-migrator.php routes= in='.DRL_FIRST;
    $expected[] = 'reload';
    $expected[] = 'queue:restart site=worker db=gms_worker config=bootstrap/cache/config-worker.php routes=bootstrap/cache/routes-worker.php in='.DRL_FIRST;
    $expected[] = 'queue:restart site=sender db=gms_sender config=bootstrap/cache/config-sender.php routes=bootstrap/cache/routes-sender.php in='.DRL_FIRST;

    expect($status)->toBe(0, $output)
        ->and(drlLog($base))->toBe($expected)
        ->and(drlCurrent($base))->toBe(DRL_FIRST)
        ->and(readlink($base.'/current'))->toBe('releases/'.DRL_FIRST)
        ->and(file_exists($base.'/previous-release'))->toBeFalse()
        ->and(readlink($base.'/releases/'.DRL_FIRST.'/storage'))->toBe($base.'/shared/storage')
        ->and(is_dir($base.'/shared/storage/app/livewire-tmp'))->toBeTrue()
        ->and(sprintf('%o', fileperms($base.'/shared/storage/app/private') & 0777))->toBe('750')
        ->and(file_exists($base.'/releases/'.DRL_FIRST.'/bootstrap/cache/config-staff.php'))->toBeTrue()
        ->and($output)->toContain('release OK: '.DRL_FIRST.' (aaaaaaa)');

    drlForget($base);
});

it('records the release that ran before, and keeps it when pruning', function () {
    $base = drlServer("GMS_BACKUP_CMD=true\nGMS_KEEP_RELEASES=2\n");
    drlShip($base, DRL_FIRST);
    drlShip($base, DRL_SECOND);
    [$status, $output] = drlShip($base, DRL_THIRD);

    expect($status)->toBe(0, $output)
        ->and(drlCurrent($base))->toBe(DRL_THIRD)
        ->and(trim((string) file_get_contents($base.'/previous-release')))->toBe(DRL_SECOND)
        ->and(is_dir($base.'/releases/'.DRL_FIRST))->toBeFalse()
        ->and(is_dir($base.'/releases/'.DRL_SECOND))->toBeTrue();

    // A release named before the others is still never pruned while it goes live.
    $older = '20261212T090000Z-0000000';
    [$status, $output] = drlShip($base, $older);
    expect($status)->toBe(0, $output)
        ->and(drlCurrent($base))->toBe($older)
        ->and(is_dir($base.'/releases/'.$older))->toBeTrue()
        ->and(is_dir($base.'/releases/'.DRL_THIRD))->toBeTrue();

    drlForget($base);
});

it('never prunes the release a rollback would go back to, however old', function () {
    $base = drlServer("GMS_BACKUP_CMD=true\nGMS_KEEP_RELEASES=2\n");
    $oldest = '20261212T080000Z-1111111';
    $before = '20261212T090000Z-2222222';
    $next = '20261212T100000Z-3333333';
    drlShip($base, $oldest);
    drlShip($base, $before);
    // Three newer releases copied but never made live.
    foreach ([DRL_FIRST, DRL_SECOND, DRL_THIRD] as $name) {
        drlRelease($base, $name);
    }

    [$status, $output] = drlShip($base, $next);

    $left = array_values(array_diff(scandir($base.'/releases') ?: [], ['.', '..']));
    expect($status)->toBe(0, $output)
        ->and(trim((string) file_get_contents($base.'/previous-release')))->toBe($before)
        ->and($left)->toBe([$before, $next, DRL_SECOND, DRL_THIRD]);

    drlForget($base);
});

it('leaves the live release alone when a step before the switch fails', function (string $fail, array $missing) {
    $base = drlServer();
    drlShip($base, DRL_FIRST);
    unlink($base.'/log');

    $settings = $fail === 'backup'
        ? "GMS_BACKUP_CMD='echo backup >> \"\$DRL_LOG\"; exit 1'\nGMS_RELOAD_CMD='echo reload >> \"\$DRL_LOG\"'\n"
        : null;
    if ($settings !== null) {
        drlWrite($base.'/shared/env/deploy.env', $settings);
    }
    [$status, $output] = drlShip($base, DRL_SECOND, $settings === null ? ['DRL_FAIL' => $fail] : []);

    $log = implode("\n", drlLog($base));
    expect($status)->not->toBe(0)
        ->and(drlCurrent($base))->toBe(DRL_FIRST)
        ->and(file_exists($base.'/previous-release'))->toBeFalse()
        ->and($output)->toContain(DRL_SECOND.' is not live');
    foreach ($missing as $step) {
        expect($log)->not->toContain($step);
    }

    drlForget($base);
})->with([
    'a site config' => ['config:cache staff', ['backup', 'migrate', 'reload']],
    'the backup' => ['backup', ['migrate', 'reload']],
    'the migrations' => ['migrate', ['reload', 'queue:restart']],
]);

it('refuses a release that is not ready, or a server that is not set up', function (Closure $spoil, string $message) {
    $base = drlServer();
    drlRelease($base, DRL_FIRST);
    $name = $spoil($base, $base.'/releases/'.DRL_FIRST) ?? DRL_FIRST;
    $script = $base.'/releases/'.DRL_FIRST.'/scripts/deploy/release.sh';

    [$status, $output] = drlRun($base, $script, [$name]);

    expect($status)->not->toBe(0)
        ->and($output)->toContain($message)
        ->and(drlLog($base))->toBe([])
        ->and(drlCurrent($base))->toBeNull();

    drlForget($base);
})->with([
    'a .env in the release' => [function (string $base, string $release) {
        touch($release.'/.env.production');

        return null;
    }, 'holds a .env file'],
    'an env file others can read' => [function (string $base) {
        chmod($base.'/shared/env/staff.env', 0644);

        return null;
    }, 'staff.env has mode 644'],
    'an env file that is a link' => [function (string $base) {
        rename($base.'/shared/env/worker.env', $base.'/worker.env');
        symlink($base.'/worker.env', $base.'/shared/env/worker.env');

        return null;
    }, 'is a symbolic link'],
    'no migrator settings' => [function (string $base) {
        unlink($base.'/shared/env/migrator.env');

        return null;
    }, 'migrator.env is missing'],
    'no backup command' => [function (string $base) {
        drlWrite($base.'/shared/env/deploy.env', "GMS_RELOAD_CMD=true\n");

        return null;
    }, 'never migrates without a backup'],
    'no vendor' => [function (string $base, string $release) {
        unlink($release.'/vendor/autoload.php');

        return null;
    }, 'vendor/ is missing'],
    'no REVISION' => [function (string $base, string $release) {
        unlink($release.'/REVISION');

        return null;
    }, 'REVISION is missing'],
    'a name that is not <time>-<commit>' => [fn () => 'latest', 'usage: release.sh'],
    'another release\'s script' => [function (string $base) {
        drlRelease($base, DRL_SECOND);

        return DRL_SECOND;
    }, 'run the release.sh of the release being made live'],
    'an unknown process' => [function (string $base) {
        drlWrite($base.'/shared/env/deploy.env', "GMS_BACKUP_CMD=true\nGMS_PROCESSES='citizen mail'\n");

        return null;
    }, 'unknown process: mail'],
    'a line that is not KEY=value' => [function (string $base) {
        drlWrite($base.'/shared/env/citizen.env', "GMS_SITE=citizen\nexport DB_USERNAME\n");

        return null;
    }, 'not KEY=value'],
    'an env file copied from another process' => [function (string $base) {
        drlWrite($base.'/shared/env/citizen.env', "GMS_SITE='staff'\nDB_USERNAME=gms_citizen\n");

        return null;
    }, 'citizen.env must set GMS_SITE=citizen'],
    'an env file with no site' => [function (string $base) {
        drlWrite($base.'/shared/env/sender.env', "DB_USERNAME=gms_worker\n");

        return null;
    }, 'sender.env must set GMS_SITE=sender'],
]);

it('reads the site from the env file alone, not from the deploy account\'s shell', function () {
    $base = drlServer();
    drlRelease($base, DRL_FIRST);
    drlWrite($base.'/shared/env/sender.env', "DB_USERNAME=gms_worker\n");

    [$status, $output] = drlRun($base, $base.'/releases/'.DRL_FIRST.'/scripts/deploy/release.sh', [DRL_FIRST], ['GMS_SITE' => 'sender']);

    expect($status)->not->toBe(0)
        ->and($output)->toContain('sender.env must set GMS_SITE=sender')
        ->and(drlLog($base))->toBe([]);

    drlForget($base);
});

it('reads env files as data, never as shell code', function () {
    $base = drlServer();
    drlWrite($base.'/shared/env/citizen.env', "GMS_SITE=citizen\nDB_USERNAME=\$(touch {$base}/ran)`touch {$base}/ran`\n");

    [$status, $output] = drlShip($base, DRL_FIRST);

    expect($status)->toBe(0, $output)
        ->and(file_exists($base.'/ran'))->toBeFalse()
        ->and(drlLog($base)[0])->toContain("db=\$(touch {$base}/ran)`touch {$base}/ran`");

    drlForget($base);
});

it('rolls back once to the release before, and never reverses migrations', function () {
    $base = drlServer();
    drlShip($base, DRL_FIRST);
    drlShip($base, DRL_SECOND);
    unlink($base.'/log');

    $rollback = $base.'/releases/'.DRL_SECOND.'/scripts/deploy/rollback.sh';
    [$status, $output] = drlRun($base, $rollback);

    expect($status)->toBe(0, $output)
        ->and(drlCurrent($base))->toBe(DRL_FIRST)
        ->and(trim((string) file_get_contents($base.'/failed-release')))->toBe(DRL_SECOND)
        ->and(file_exists($base.'/previous-release'))->toBeFalse()
        ->and(is_dir($base.'/releases/'.DRL_SECOND))->toBeTrue()
        ->and(drlLog($base))->toBe([
            'reload',
            'queue:restart site=worker db=gms_worker config=bootstrap/cache/config-worker.php routes=bootstrap/cache/routes-worker.php in='.DRL_FIRST,
            'queue:restart site=sender db=gms_sender config=bootstrap/cache/config-sender.php routes=bootstrap/cache/routes-sender.php in='.DRL_FIRST,
        ])
        ->and($output)->toContain('rolled back to '.DRL_FIRST.' (aaaaaaa)');

    // A second run does not flip back to the release that failed.
    [$status, $output] = drlRun($base, $rollback);
    expect($status)->not->toBe(0)
        ->and($output)->toContain('nothing to roll back to')
        ->and(drlCurrent($base))->toBe(DRL_FIRST);

    drlForget($base);
});

it('has nothing to roll back to after the first release', function () {
    $base = drlServer();
    drlShip($base, DRL_FIRST);

    [$status, $output] = drlRun($base, $base.'/releases/'.DRL_FIRST.'/scripts/deploy/rollback.sh');

    expect($status)->not->toBe(0)
        ->and($output)->toContain('nothing to roll back to')
        ->and(drlCurrent($base))->toBe(DRL_FIRST);

    drlForget($base);
});

it('prepares an empty release folder, and refuses one that exists', function () {
    $base = drlServer();
    $script = drlRepo().'/scripts/deploy/pre-release.sh';

    [$status, $output] = drlRun($base, $script, [DRL_FIRST]);
    expect($status)->toBe(0, $output)
        ->and(scandir($base.'/releases/'.DRL_FIRST))->toBe(['.', '..'])
        ->and(drlCurrent($base))->toBeNull();

    [$status, $output] = drlRun($base, $script, [DRL_FIRST]);
    expect($status)->not->toBe(0)->and($output)->toContain('already exists');

    [$status, $output] = drlRun($base, $script, ['../x']);
    expect($status)->not->toBe(0)->and($output)->toContain('usage: pre-release.sh');

    [$status, $output] = drlRun($base, $script, [DRL_SECOND], ['GMS_MIN_FREE_MB' => '999999999']);
    expect($status)->not->toBe(0)
        ->and($output)->toContain('MB needed')
        ->and(is_dir($base.'/releases/'.DRL_SECOND))->toBeFalse();

    unlink($base.'/shared/env/migrator.env');
    [$status, $output] = drlRun($base, $script, [DRL_SECOND]);
    expect($status)->not->toBe(0)->and($output)->toContain('migrator.env is missing');

    drlForget($base);
});
