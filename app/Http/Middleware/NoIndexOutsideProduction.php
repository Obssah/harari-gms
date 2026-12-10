<?php

/*
 * Ported from obssa/harari-ita-portal@9b1af658d063ceaf1f88be4afb55c678c845eb97:app/Http/Middleware/NoIndexOutsideProduction.php.
 * Changes: the portal's host name is removed from the comment;
 * staging is always noindex (ADR-0024) (port-list.md part 2).
 */

namespace App\Http\Middleware;

use App\Support\Locale\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps every non-production environment (staging, local, testing) out of
 * search engines, so test content is never indexed (ADR-0024).
 */
final class NoIndexOutsideProduction
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        // i18n.md §4.4: a language hidden from visitors is not indexed either.
        if (! app()->environment('production') || Locales::isHidden(app()->getLocale())) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }
}
