<?php

declare(strict_types=1);

/*
| Staging on the shared cPanel account (ADR-0039): each site's document root
| holds a two-line index.php, written by after-switch.sh, that names the site
| and requires this file from the live release. This file then runs that
| same release's public/index.php, so one request runs one release.
*/

require __DIR__.'/server-vars.php';

$site = defined('GMS_CPANEL_SITE') ? (string) constant('GMS_CPANEL_SITE') : '';

/** @var array<string, mixed> $server */
$server = $_SERVER;
$_SERVER = gms_cpanel_server_vars($server, $site);

foreach (['APP_CONFIG_CACHE', 'APP_ROUTES_CACHE'] as $key) {
    $_ENV[$key] = $_SERVER[$key];
    putenv($key.'='.$_SERVER[$key]);
}

foreach (['REMOTE_ADDR', 'HTTP_USER_AGENT', 'HTTP_X_FORWARDED_FOR'] as $key) {
    if (! array_key_exists($key, $_SERVER)) {
        putenv($key);
    }
}

require dirname(__DIR__, 3).'/public/index.php';
