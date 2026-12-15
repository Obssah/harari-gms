<?php

namespace App\Http\Controllers\Citizen;

use Illuminate\Http\RedirectResponse;

/**
 * Clear-Site-Data on the citizen site's two ways of leaving (ASVS V14.3.1;
 * asvs-verification.md V14.3; issue #1040; Q297): signing out of an
 * account and "Leave now" on a tracked case. The browser drops its HTTP
 * cache and its back/forward cache, so the back button on a shared phone
 * or a kebele office computer shows no case page.
 *
 * Only "cache": the site keeps nothing in the browser's storage or cookies
 * that a sign-out should drop (TM-9.2, tests/prototype/citizen-storage-check.js),
 * while "storage" and "cookies" would also drop the language choice, and on
 * a walk-in desk's citizen display its enrolment cookie and the key it
 * keeps in IndexedDB (ADR-0030). The session itself ends on the server.
 */
final class ClearSiteCache
{
    public const VALUE = '"cache"';

    public static function on(RedirectResponse $response): RedirectResponse
    {
        $response->headers->set('Clear-Site-Data', self::VALUE);

        return $response;
    }
}
