<?php

use App\Jobs\ScanEvidenceJob;

/*
| The staging server's own files (scripts/deploy/README.md, "The server's own
| files"; issue #615). Read as text: every process the release scripts know
| has its pool or unit, each runs on its own cached config, and the citizen
| site neither passes nor logs a client's address or user agent.
*/

const DSF_DIR = 'scripts/deploy/server';
const DSF_SITES = ['citizen', 'staff'];
const DSF_UNITS = ['worker' => 'gms-worker.service', 'sender' => 'gms-sender.service', 'scheduler' => 'gms-scheduler.service'];

function dsfRead(string $path): string
{
    $file = dirname(__DIR__, 2).'/'.$path;
    expect(is_file($file))->toBeTrue("{$path} is missing");

    return (string) file_get_contents($file);
}

/** @return list<string> the lines that are not comments */
function dsfLines(string $path, string $comment = '#'): array
{
    return array_values(array_filter(
        array_map('trim', explode("\n", dsfRead($path))),
        fn (string $line): bool => $line !== '' && ! str_starts_with($line, $comment),
    ));
}

/** @return list<string> the values of one key in a systemd unit */
function dsfUnit(string $unit, string $key): array
{
    $values = [];
    foreach (dsfLines(DSF_DIR.'/systemd/'.$unit) as $line) {
        if (str_starts_with($line, $key.'=')) {
            $values[] = substr($line, strlen($key) + 1);
        }
    }

    return $values;
}

it('has a pool, a site or a unit for every process the release scripts know', function () {
    preg_match('/GMS_PROCESSES="\$\{GMS_PROCESSES:-([a-z ]+)\}"/', dsfRead('scripts/deploy/lib.sh'), $match);
    $processes = explode(' ', $match[1] ?? '');

    expect($processes)->toBe([...DSF_SITES, ...array_keys(DSF_UNITS)]);
    foreach (DSF_SITES as $site) {
        $pool = dsfLines(DSF_DIR."/php-fpm/gms-{$site}.conf", ';');
        $nginx = dsfLines(DSF_DIR."/nginx/gms-{$site}.conf");

        expect($pool)->toContain("[gms-{$site}]", 'clear_env = yes', "listen = /run/php/gms-{$site}.sock")
            ->and(array_values(array_filter($pool, fn (string $line): bool => str_starts_with($line, 'env['))))->toBe([
                "env[APP_CONFIG_CACHE] = bootstrap/cache/config-{$site}.php",
                "env[APP_ROUTES_CACHE] = bootstrap/cache/routes-{$site}.php",
            ])
            ->and($nginx)->toContain(
                'root /srv/gms/current/public;',
                "fastcgi_pass unix:/run/php/gms-{$site}.sock;",
                'fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;',
                'location = /index.php {',
                'location ~ \.php$ {',
                'auth_basic_user_file /etc/nginx/gms-staging.htpasswd;',
                'ssl_protocols TLSv1.3;',
            );
    }
    foreach (DSF_UNITS as $process => $unit) {
        expect(dsfUnit($unit, 'Environment'))->toBe(["APP_CONFIG_CACHE=bootstrap/cache/config-{$process}.php"])
            ->and(dsfUnit($unit, 'Restart'))->toBe(['always']);
    }
});

it('runs every unit as the deploy account from the live release, writing only shared storage', function () {
    $units = array_map('basename', glob(dirname(__DIR__, 2).'/'.DSF_DIR.'/systemd/*.service') ?: []);

    expect($units)->toEqualCanonicalizing([...array_values(DSF_UNITS), 'gms-upload-sweep.service']);
    foreach ($units as $unit) {
        expect(dsfUnit($unit, 'User'))->toBe(['deploy'])
            ->and(dsfUnit($unit, 'WorkingDirectory'))->toBe(['/srv/gms/current'])
            ->and(dsfUnit($unit, 'ExecStart')[0] ?? '')->toStartWith('/usr/bin/php /srv/gms/current/artisan ')
            ->and(dsfUnit($unit, 'ProtectSystem'))->toBe(['strict'])
            ->and(dsfUnit($unit, 'ReadWritePaths'))->toBe(['/srv/gms/shared/storage'])
            ->and(dsfUnit($unit, 'NoNewPrivileges'))->toBe(['yes'])
            ->and(dsfUnit($unit, 'PrivateTmp'))->toBe(['yes']);
    }
});

it('gives each process its own command', function () {
    $command = fn (string $unit): string => substr(dsfUnit($unit, 'ExecStart')[0], strlen('/usr/bin/php /srv/gms/current/artisan '));
    preg_match("/env\('GMS_HEALTH_QUEUES', '([a-z,-]+)'\)/", dsfRead('config/gms.php'), $health);
    preg_match('/--queue=([a-z,-]+)/', $command('gms-worker.service'), $queues);
    $served = explode(',', $queues[1] ?? '');

    expect($command('gms-sender.service'))->toBe('schedule:work')
        ->and($command('gms-scheduler.service'))->toBe('schedule:work')
        ->and($command('gms-worker.service'))->toStartWith('queue:work ')
        // The worker serves every queue the health checks watch, the scan first.
        ->and($served[0] ?? '')->toBe(ScanEvidenceJob::QUEUE)
        ->and($served)->toEqualCanonicalizing(explode(',', $health[1] ?? ''))
        ->and($command('gms-upload-sweep.service'))->toBe('gms:upload-temp-sweep')
        ->and(dsfUnit('gms-upload-sweep.service', 'Environment'))->toBe(['APP_CONFIG_CACHE=bootstrap/cache/config-staff.php'])
        ->and(dsfUnit('gms-upload-sweep.service', 'Type'))->toBe(['oneshot'])
        ->and(dsfLines(DSF_DIR.'/systemd/gms-upload-sweep.timer'))->toContain('OnCalendar=minutely', 'WantedBy=timers.target');
});

it('passes no client address or user agent to the citizen site, and logs none', function () {
    $nginx = dsfLines(DSF_DIR.'/nginx/gms-citizen.conf');
    $text = implode("\n", $nginx);
    preg_match("/^log_format gms_citizen '([^']*)';$/m", $text, $format);
    $errorLogs = array_values(array_filter($nginx, fn (string $line): bool => str_starts_with($line, 'error_log ')));
    $accessLogs = array_values(array_filter($nginx, fn (string $line): bool => str_starts_with($line, 'access_log ')));

    expect($format[1] ?? null)->not->toBeNull();
    foreach (['$remote_addr', '$binary_remote_addr', '$http_', '$request_uri', '$args', '$query_string', '$request '] as $variable) {
        expect($format[1] ?? '')->not->toContain($variable);
    }
    // PHP gets only the parameters listed, never nginx's own defaults.
    foreach (['include ', 'REMOTE_ADDR', 'REMOTE_PORT', 'real_ip'] as $word) {
        expect($text)->not->toContain($word);
    }
    expect($accessLogs)->toBe(['access_log off;', 'access_log /var/log/nginx/gms-citizen.access.log gms_citizen;'])
        ->and($errorLogs)->toHaveCount(2)
        ->and(array_unique(array_map(fn (string $line): string => (string) strrchr($line, ' '), $errorLogs)))->toBe([' emerg;'])
        ->and($nginx)->toContain(
            'fastcgi_param HTTP_USER_AGENT "";',
            'fastcgi_param HTTP_X_FORWARDED_FOR "";',
            'fastcgi_param HTTP_X_REAL_IP "";',
            'fastcgi_param HTTP_FORWARDED "";',
            'fastcgi_param HTTP_TRUE_CLIENT_IP "";',
            'listen 443 ssl http2 default_server;',
        );
});

it('lets the deploy account restart exactly the processes that keep their release', function () {
    $restarted = [];
    foreach (glob(dirname(__DIR__, 2).'/'.DSF_DIR.'/systemd/*.service') ?: [] as $file) {
        if (str_contains((string) file_get_contents($file), '/artisan schedule:work')) {
            $restarted[] = basename($file);
        }
    }
    sort($restarted);

    expect(dsfLines(DSF_DIR.'/sudoers/gms-deploy'))->toBe([
        'deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.4-fpm.service, /usr/bin/systemctl restart '.implode(' ', $restarted),
    ])
        ->and($restarted)->toBe(['gms-scheduler.service', 'gms-sender.service'])
        ->and(dsfRead('scripts/deploy/README.md'))->toContain('restart '.implode(' ', $restarted)."'");
});

it('closes the SMS webhook at the citizen edge until the aggregators are known (ADR-0036; issue #1010)', function () {
    $text = implode("\n", dsfLines(DSF_DIR.'/nginx/gms-citizen.conf'));

    expect($text)->toContain("location = /api/v1/sms/inbound {\ndeny all;\n}");
});
