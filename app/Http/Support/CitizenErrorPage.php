<?php

namespace App\Http\Support;

use App\Support\Locale\Locales;
use App\Support\Site;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The citizen site's error pages (screen A31; issue #894; Q262): an answer
 * built from an exception (a 404, an expired form, a file too large, a
 * server error) becomes a page in the citizen's language, in the site's
 * frame, saying what happened and what to do next. Never a message, class,
 * file or stack (Q218).
 *
 * Only the citizen site's pages: the API keeps its JSON, the staff site
 * keeps Filament's own answers, and a 500 with debug on keeps Laravel's
 * page for a developer. The status and headers stay as they were (a
 * 429's Retry-After, the security headers); only the body changes, and it
 * is never kept by a cache.
 *
 * An expired form (419) gives back the words the citizen wrote in it, so
 * a session that ended while they typed loses nothing (KeptWords;
 * issue #902; Q266).
 */
final class CitizenErrorPage
{
    /** The statuses with their own text; any other 4xx or 5xx gets "other". */
    public const KNOWN = [403, 404, 413, 419, 429, 500, 503];

    public static function replace(Response $response, Throwable $e, Request $request): Response
    {
        $status = $response->getStatusCode();
        if ($status < 400 || Site::currentOrNull() !== Site::Citizen || $request->is('api/*') || $request->expectsJson()) {
            return $response;
        }
        if ($status >= 500 && (bool) config('app.debug')) {
            return $response;
        }

        try {
            $locale = self::locale($request);
            app()->setLocale($locale);
            Carbon::setLocale($locale);
            URL::defaults(['locale' => $locale]);

            $body = view('citizen.error', [
                'status' => $status,
                'kind' => self::kind($status),
                // An expired form gives back its words, if the browser says it came from this site (Q266).
                'kept' => $status === 419 && KeptWords::fromThisSite($request) ? KeptWords::texts($request) : [],
            ])->render();
        } catch (Throwable $failed) {
            // The page itself failed: keep the generic answer, and say so in the log.
            report($failed);

            return $response;
        }

        $response->setContent($body);
        $response->headers->set('Content-Type', 'text/html; charset=UTF-8');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->remove('Content-Length');

        return $response;
    }

    /** Which text a status gets: a method a page does not take reads as "not found". */
    public static function kind(int $status): string
    {
        return match (true) {
            $status === 405 => '404',
            in_array($status, self::KNOWN, true) => (string) $status,
            default => 'other',
        };
    }

    /** The page's own language when the locale routes set it; else as Locales::fromRequest. */
    private static function locale(Request $request): string
    {
        $route = $request->route();
        $locale = $route instanceof Route ? $route->originalParameter('locale') : null;

        return is_string($locale) && Locales::isSupported($locale) ? $locale : Locales::fromRequest($request);
    }
}
