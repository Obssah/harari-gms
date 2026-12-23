<?php

declare(strict_types=1);

/*
| Staging on the shared cPanel account (ADR-0039). The web server there is
| the host's, so what the nginx sites in ../server/nginx do on a VM is done
| here, in PHP, before Laravel starts:
|
| - each site runs on its own cached config and routes (release.sh caches
|   them from shared/env/<site>.env), as its PHP-FPM pool sets on a VM;
| - the citizen site never sees the visitor's address, user agent or a
|   forwarded address (CLAUDE.md; TM-1.1; data-model.md §10). The staff site
|   keeps them: GuardStaffSite and the audit log need them.
|
| Tested by tests/Unit/DeployCpanelTest.php.
*/

/**
 * @param  array<string, mixed>  $server
 * @return array<string, mixed>
 */
function gms_cpanel_server_vars(array $server, string $site): array
{
    if (! in_array($site, ['citizen', 'staff'], true)) {
        throw new InvalidArgumentException("Unknown site: {$site}");
    }

    $server['APP_CONFIG_CACHE'] = "bootstrap/cache/config-{$site}.php";
    $server['APP_ROUTES_CACHE'] = "bootstrap/cache/routes-{$site}.php";

    if ($site === 'citizen') {
        foreach (array_keys($server) as $key) {
            if (str_starts_with($key, 'HTTP_CF_')) {
                unset($server[$key]);
            }
        }

        foreach (['REMOTE_ADDR', 'REMOTE_HOST', 'REMOTE_PORT', 'HTTP_USER_AGENT', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED', 'HTTP_TRUE_CLIENT_IP', 'HTTP_CLIENT_IP'] as $key) {
            unset($server[$key]);
        }
    }

    return $server;
}
