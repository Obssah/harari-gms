<?php

/*
| Project rules that never change (CLAUDE.md), checked on the code base.
*/

/**
 * @return list<string>
 */
function gmsLockedPackageNames(): array
{
    $lock = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.lock'), true);

    return array_map(
        fn (array $package): string => strtolower($package['name']),
        [...$lock['packages'], ...$lock['packages-dev']],
    );
}

/**
 * @return list<string> PHP files under the given directories, relative to the repository root
 */
function gmsPhpFiles(string ...$dirs): array
{
    $root = dirname(__DIR__, 2);
    $files = [];

    foreach ($dirs as $dir) {
        if (! is_dir("{$root}/{$dir}")) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}", FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }

    sort($files);

    return $files;
}

it('installs no tracker, CAPTCHA, foreign error-reporting or machine-translation package', function () {
    // No trackers, analytics SDKs, reCAPTCHA or foreign SaaS for citizen data;
    // Harari text from human translators only; no Cloudflare, Drupal or CiviCRM.
    $banned = '~^(sentry/|bugsnag/|rollbar/|newrelic/|honeybadger-io/|laravel/nightwatch|'
        .'google/recaptcha|.*recaptcha|.*turnstile|.*hcaptcha|'
        .'segmentio/|posthog/|mixpanel/|.*google-analytics|.*matomo|spatie/laravel-analytics|'
        .'cloudflare/|.*cloudflare|drupal/|civicrm/|'
        .'google/cloud-translate|deeplcom/|stichoza/google-translate)~';

    $found = array_values(array_filter(gmsLockedPackageNames(), fn (string $name): bool => (bool) preg_match($banned, $name)));

    expect($found)->toBe([]);
});

it('never reads a client IP address or user agent in the app (data-model.md §10)', function () {
    // Staff login events are the only place a staff IP is kept (ADR-0023).
    // When that code lands, its file is added here, and nowhere else.
    // RestrictStaffNetwork compares the staff client's address with the
    // allowed ranges and drops it (architecture.md §6); it runs only on the
    // staff site.
    $allowed = [
        'app/Filament/Auth/Login.php',
        'app/Http/Middleware/RestrictStaffNetwork.php',
        // The staff address for step-up and configuration audits (#406).
        'app/Filament/Support/StaffAddress.php',
    ];

    $pattern = '~->ips?\(|getClientIps?\(|->userAgent\(|HTTP_USER_AGENT|REMOTE_ADDR|HTTP_X_FORWARDED_FOR|HTTP_X_REAL_IP~';
    $offenders = [];

    foreach (gmsPhpFiles('app', 'routes', 'bootstrap') as $file) {
        if (! in_array($file, $allowed, true) && preg_match($pattern, (string) file_get_contents(dirname(__DIR__, 2).'/'.$file))) {
            $offenders[] = $file;
        }
    }

    expect($offenders)->toBe([]);
});

it('writes audit events only through the one audit writer (architecture.md §4.1 rule 3)', function () {
    $offenders = array_values(array_filter(
        gmsPhpFiles('app', 'routes', 'bootstrap'),
        fn (string $file): bool => $file !== 'app/Audit/AuditWriter.php'
            && (bool) preg_match('~gms_audit|audit\.append~', (string) file_get_contents(dirname(__DIR__, 2).'/'.$file)),
    ));

    expect($offenders)->toBe([]);
});

it('keeps sessions out of the database, whose session table stores IP and user agent', function () {
    $config = (string) file_get_contents(dirname(__DIR__, 2).'/config/session.php');

    expect($config)->toContain("env('SESSION_DRIVER', 'redis')")
        ->and(gmsPhpFiles('database/migrations'))->each(
            fn ($file) => $file->not->toContain('sessions')
        );
});

it('requires PHP 8.4 and locks dependencies for it', function () {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true);

    expect($composer['require']['php'])->toBe('^8.4')
        ->and($composer['config']['platform']['php'])->toStartWith('8.4.');
});
