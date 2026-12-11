<?php

/*
 * Ported from obssa/harari-ita-portal@9b1af658d063ceaf1f88be4afb55c678c845eb97:app/Http/Controllers/Public/RedirectToPreferredLocale.php.
 * Changes: namespace App\Http\Controllers\Citizen; the query string is
 * read with getString(); a hidden
 * language is chosen from the cookie only, never from the browser
 * (i18n.md §4.4) (port-list.md part 2).
 */

namespace App\Http\Controllers\Citizen;

use App\Support\Locale\Locales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "/" sends visitors to their language: the remembered cookie, then the
 * browser's Accept-Language, then the site default (i18n.md §1).
 */
final class RedirectToPreferredLocale
{
    public function __invoke(Request $request): RedirectResponse
    {
        $locale = self::chosen($request);

        // The visitor's own query string, unsorted (campaign links stay recognisable).
        $query = $request->server->getString('QUERY_STRING');

        return redirect('/'.$locale.($query !== '' ? '?'.$query : ''), 302)
            // The answer depends on who asks: never let a cache share it.
            ->header('Cache-Control', 'private, no-store')
            ->header('Vary', 'Accept-Language, Cookie');
    }

    /** The visitor's language: the remembered cookie, then the browser's, then the site default. */
    public static function chosen(Request $request): string
    {
        $cookie = $request->cookie(Locales::COOKIE);

        return is_string($cookie) && Locales::isSupported($cookie)
            ? $cookie
            : (Locales::fromAcceptLanguage($request->header('Accept-Language'), shownOnly: true) ?? Locales::default());
    }
}
