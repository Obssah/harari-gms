<?php

namespace App\Http\Controllers\Citizen;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the two display calls share (issue #623): they come only from the
 * display page on this site, and their answers are never cached.
 */
final class DeskDisplayRequest
{
    /**
     * A browser says where a request comes from in Sec-Fetch-Site; anything
     * but this site's own page is refused. A client that sends no such
     * header is not a browser and gets nothing a cookie would not give it.
     */
    public static function sameOrigin(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');

        return $site === null || $site === 'same-origin';
    }

    /** @param  array<string, mixed>  $body */
    public static function json(array $body, int $status): JsonResponse
    {
        return response()->json($body, $status)
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
