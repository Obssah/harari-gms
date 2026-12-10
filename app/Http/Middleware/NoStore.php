<?php

/*
 * Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Http/Middleware/NoStore.php.
 * Changes: the doc comment names the GMS pages it is for (port-list.md part 4).
 */

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages that show a person's own case: the receipt, the case view and
 * anything behind the receipt + PIN, and every staff page. Never kept by a
 * browser, a shared computer's back button or any cache.
 */
final class NoStore
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
