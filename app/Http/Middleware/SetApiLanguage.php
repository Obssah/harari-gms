<?php

/*
 * Ported from obssa/harari-ita-portal@9b1af658d063ceaf1f88be4afb55c678c845eb97:app/Http/Middleware/SetApiLanguage.php.
 * Changes: the doc comment cites ADR-0021 (port-list.md part 2).
 */

namespace App\Http\Middleware;

use App\Support\Locale\Locales;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * The language of an /api/v1 answer for the mobile app and SMS (ADR-0021):
 * `?lang=`, otherwise the Accept-Language header, otherwise the default
 * language.
 */
final class SetApiLanguage
{
    public function handle(Request $request, Closure $next): Response
    {
        $asked = $request->query('lang');
        if ($asked !== null && ! Locales::isSupported(is_string($asked) ? $asked : null)) {
            return response()->json([
                'message' => __('api.error.language', ['languages' => implode(', ', Locales::all())]),
            ], 422);
        }

        $locale = is_string($asked) ? $asked : (Locales::fromAcceptLanguage($request->headers->get('Accept-Language')) ?? Locales::default());
        app()->setLocale($locale);
        URL::defaults(['locale' => $locale]);

        $response = $next($request);
        $response->headers->set('Content-Language', $locale);

        // Ethiopic text as it is, not as \u escapes: Amharic answers are about half the size.
        if ($response instanceof JsonResponse) {
            $response->setEncodingOptions($response->getEncodingOptions() | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $response;
    }
}
