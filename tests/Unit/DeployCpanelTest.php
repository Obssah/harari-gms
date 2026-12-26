<?php

/*
| Staging on the shared cPanel account (ADR-0039; scripts/deploy/cpanel):
| the scripts parse, the citizen site never sees an address or a user agent,
| cron runs only the GMS's own commands, and after-switch.sh writes each
| site's document root for real, keeping what cPanel wrote.
*/

const DCP_DIR = 'scripts/deploy/cpanel';

require_once dirname(__DIR__, 2).'/'.DCP_DIR.'/server-vars.php';

it('has cPanel scripts that bash can parse', function (string $script) {
    $path = dirname(__DIR__, 2).'/'.DCP_DIR."/{$script}";

    exec('bash -n '.escapeshellarg($path).' 2>&1', $output, $status);

    expect($status)->toBe(0, implode("\n", $output))
        ->and(is_executable($path))->toBeTrue("{$script} is executable");
})->with(['stack.sh', 'run.sh', 'after-switch.sh', 'deploy-only.sh']);

it('uses no process substitution in the scripts that run on the server, which has no /dev/fd', function (string $script) {
    $text = (string) file_get_contents(dirname(__DIR__, 2)."/scripts/deploy/{$script}");

    expect($text)->not->toMatch('/<\(|>\(/');
})->with(['pre-release.sh', 'release.sh', 'rollback.sh', 'lib.sh', 'cpanel/stack.sh', 'cpanel/run.sh', 'cpanel/after-switch.sh', 'cpanel/deploy-only.sh']);

it('gives the citizen site no address, user agent or forwarded address', function () {
    $server = gms_cpanel_server_vars([
        'REMOTE_ADDR' => '192.0.2.10',
        'REMOTE_PORT' => '51515',
        'HTTP_USER_AGENT' => 'Test/1.0',
        'HTTP_X_FORWARDED_FOR' => '192.0.2.11',
        'HTTP_X_REAL_IP' => '192.0.2.12',
        'HTTP_FORWARDED' => 'for=192.0.2.13',
        'HTTP_TRUE_CLIENT_IP' => '192.0.2.14',
        'HTTP_CF_CONNECTING_IP' => '192.0.2.15',
        'HTTP_CF_IPCOUNTRY' => 'ET',
        'HTTP_ACCEPT_LANGUAGE' => 'am',
        'REQUEST_URI' => '/am',
    ], 'citizen');

    expect(implode(' ', array_map('strval', $server)))->not->toContain('192.0.2.')
        ->and($server)->not->toHaveKeys(['REMOTE_ADDR', 'REMOTE_PORT', 'HTTP_USER_AGENT', 'HTTP_CF_IPCOUNTRY'])
        ->and($server['HTTP_ACCEPT_LANGUAGE'])->toBe('am')
        ->and($server['REQUEST_URI'])->toBe('/am')
        ->and($server['APP_CONFIG_CACHE'])->toBe('bootstrap/cache/config-citizen.php')
        ->and($server['APP_ROUTES_CACHE'])->toBe('bootstrap/cache/routes-citizen.php');
});

it('keeps the staff site address, which GuardStaffSite and the audit log need', function () {
    $server = gms_cpanel_server_vars(['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'Test/1.0'], 'staff');

    expect($server['REMOTE_ADDR'])->toBe('192.0.2.10')
        ->and($server['HTTP_USER_AGENT'])->toBe('Test/1.0')
        ->and($server['APP_CONFIG_CACHE'])->toBe('bootstrap/cache/config-staff.php');
});

it('refuses a site it does not know', function () {
    gms_cpanel_server_vars([], 'worker');
})->throws(InvalidArgumentException::class);

it('runs from cron only the GMS commands, each line tagged gms', function () {
    $lines = array_values(array_filter(
        file(dirname(__DIR__, 2).'/'.DCP_DIR.'/gms.cron', FILE_IGNORE_NEW_LINES) ?: [],
        fn (string $line): bool => trim($line) !== '' && ! str_starts_with($line, '#'),
    ));

    expect($lines)->toHaveCount(6);
    foreach ($lines as $line) {
        expect($line)->toMatch('/ # gms(-[a-z-]+)?$/')
            ->and($line)->toMatch('#^\S+ \S+ \S+ \S+ \S+ /bin/bash \$HOME/(gms-stack/bin/stack\.sh (ensure|backup)|gms/current/scripts/deploy/cpanel/run\.sh (staff|worker|sender|scheduler) [a-z:-]+)( |$)#');
    }

    $worker = collect($lines)->first(fn (string $line): bool => str_ends_with($line, '# gms-worker'));
    $unit = (string) file_get_contents(dirname(__DIR__, 2).'/scripts/deploy/server/systemd/gms-worker.service');
    expect($worker)->toContain('--queue=evidence-scan,default')
        ->and($unit)->toContain('--queue=evidence-scan,default');
});

it('writes each site root and keeps the handler cPanel wrote', function () {
    $home = sys_get_temp_dir().'/gms-cpanel-'.bin2hex(random_bytes(4));
    $release = "{$home}/gms/releases/20261223T000000Z-abcdef1";
    mkdir("{$release}/public/css", 0777, true);
    mkdir("{$release}/scripts/deploy/cpanel", 0777, true);
    mkdir("{$home}/gms/shared", 0777, true);
    mkdir("{$home}/gms-sites/staff", 0777, true);
    file_put_contents("{$release}/public/index.php", '<?php');
    file_put_contents("{$release}/public/.htaccess", 'release rules');
    file_put_contents("{$release}/public/robots.txt", 'User-agent: *');
    copy(dirname(__DIR__, 2).'/'.DCP_DIR.'/stack.sh', "{$release}/scripts/deploy/cpanel/stack.sh");
    symlink('releases/20261223T000000Z-abcdef1', "{$home}/gms/current");
    file_put_contents("{$home}/gms/shared/htpasswd", 'tester:x');
    $handler = "# php -- BEGIN cPanel-generated handler, do not edit\nAddHandler application/x-httpd-alt-php84 .php\n# php -- END cPanel-generated handler, do not edit\n";
    file_put_contents("{$home}/gms-sites/staff/.htaccess", $handler);
    $ini = "; cPanel-generated php ini directives, do not edit\nlog_errors = On\n";
    file_put_contents("{$home}/gms-sites/staff/.user.ini", $ini);
    symlink("{$home}/gms/current/public/gone.js", "{$home}/gms-sites/staff/gone.js");
    chmod("{$home}/gms/releases", 0700);

    $run = function () use ($home): void {
        $env = 'HOME='.escapeshellarg($home).' GMS_DEPLOY_BASE='.escapeshellarg("{$home}/gms");
        exec("{$env} bash ".escapeshellarg(dirname(__DIR__, 2).'/'.DCP_DIR.'/after-switch.sh').' 2>&1', $output, $status);
        expect($status)->toBe(0, implode("\n", $output));
    };
    $run();
    $run();

    $citizen = (string) file_get_contents("{$home}/gms-sites/citizen/.htaccess");
    $staff = (string) file_get_contents("{$home}/gms-sites/staff/.htaccess");

    expect((string) file_get_contents("{$home}/gms-sites/citizen/index.php"))
        ->toContain("define('GMS_CPANEL_SITE', 'citizen');")
        ->toContain("require '{$home}/gms/current/scripts/deploy/cpanel/front.php';")
        ->and(substr_count($staff, '# BEGIN GMS '))->toBe(1)
        ->and($staff)->toContain($handler)
        ->and($staff)->toContain('Require valid-user')
        ->and($staff)->toContain('Satisfy Any')
        ->and($staff)->not->toContain('sms/inbound')
        ->and($citizen)->toContain('RewriteRule ^api/v1/sms/inbound$ - [F]')
        ->and($citizen)->toContain('Header always set X-Robots-Tag "noindex, nofollow"')
        ->and($citizen)->toContain('RewriteRule \.php$ - [R=404,L]')
        ->and($citizen)->toContain('RewriteRule ^(php\.ini|cgi-bin(/|$)) - [F]')
        ->and($citizen)->not->toContain('release rules')
        ->and(readlink("{$home}/gms-sites/citizen/robots.txt"))->toBe("{$home}/gms/current/public/robots.txt")
        ->and(readlink("{$home}/gms-sites/citizen/css"))->toBe("{$home}/gms/current/public/css")
        ->and(is_link("{$home}/gms-sites/staff/gone.js"))->toBeFalse()
        ->and((string) file_get_contents("{$home}/gms-sites/staff/.user.ini"))->toContain('upload_max_filesize = 6M')
        ->and((string) file_get_contents("{$home}/gms-sites/staff/.user.ini"))->toContain($ini)
        ->and(substr_count((string) file_get_contents("{$home}/gms-sites/staff/.user.ini"), '; BEGIN GMS '))->toBe(1)
        ->and(is_file("{$home}/gms-stack/bin/stack.sh"))->toBeTrue()
        ->and(fileperms("{$home}/gms/releases") & 0777)->toBe(0711);

    exec('rm -rf '.escapeshellarg($home));
});

it('lets the deploy key ask for "deploy <commit>" or "rollback" only, and runs nothing it is sent (ADR-0049)', function (string $request) {
    $home = sys_get_temp_dir().'/gms-deploy-only-'.bin2hex(random_bytes(4));
    mkdir($home);

    $env = 'HOME='.escapeshellarg($home).' SSH_ORIGINAL_COMMAND='.escapeshellarg($request);
    exec("{$env} bash ".escapeshellarg(dirname(__DIR__, 2).'/'.DCP_DIR.'/deploy-only.sh').' 2>&1', $output, $status);

    // Refused before it locks, reads GitHub or writes anything.
    expect($status)->toBe(2, implode("\n", $output))
        ->and(implode("\n", $output))->toStartWith('refused: ')
        ->and(scandir($home))->toBe(['.', '..']);

    exec('rm -rf '.escapeshellarg($home));
})->with([
    'nothing' => '',
    'a shell' => 'bash -i',
    'another command' => 'ls -la',
    'deploy without a commit' => 'deploy',
    'a short commit id' => 'deploy 0123456789ab',
    'a branch name' => 'deploy main',
    'an upper-case id' => 'deploy 0123456789ABCDEF0123456789ABCDEF01234567',
    'a second word' => 'deploy 0123456789abcdef0123456789abcdef01234567 now',
    'a command in the id' => 'deploy $(touch x)',
    'a pattern' => 'deploy *',
    'a second command' => 'rollback; ls',
    'rollback with a target' => 'rollback 20261226T000000Z-0123456789ab',
]);

it('deploys only the head of main and keeps one deploy at a time', function () {
    $text = (string) file_get_contents(dirname(__DIR__, 2).'/'.DCP_DIR.'/deploy-only.sh');

    expect($text)->toContain('REPO="https://github.com/Obssah/harari-gms.git"')
        ->and($text)->toContain('git ls-remote "$REPO" refs/heads/main')
        ->and($text)->toContain('flock -w 1500 9')
        ->and($text)->toContain('set -f')
        ->and($text)->not->toMatch('/\beval\b/')
        ->and($text)->not->toMatch('/bash -c/')
        ->and($text)->not->toContain('${GMS_DEPLOY_BASE')
        // The web server must read the static files (#1211).
        ->and($text)->not->toMatch('/^\s*umask\b/m');
});
