<?php

namespace App\Http\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The answer to a file sent from a citizen page with its progress shown
 * (screen A12; ADR-0021; issue #912). The page's script sends the file
 * itself, so that it can show how much has gone, and says so in a
 * header; a browser following the usual redirect itself would read, and
 * so lose, the message the redirect leaves for the next page. Such a
 * request gets the redirect's address instead, and the script goes there.
 * Without the header (no script), the redirect is answered as before.
 */
final class UploadAnswer
{
    public const HEADER = 'X-Upload-Progress';

    public static function for(Request $request, RedirectResponse $redirect): RedirectResponse|JsonResponse
    {
        if ($request->header(self::HEADER) !== '1') {
            return $redirect;
        }

        return response()->json(['location' => $redirect->getTargetUrl()])
            ->header('Cache-Control', 'no-store');
    }
}
