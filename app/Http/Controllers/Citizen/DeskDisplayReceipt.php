<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\CitizenDeskDisplay;
use App\Domain\Intake\DeskDisplayNotFound;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /desk-display/receipt (C14; ADR-0030, proposed; issue #623): the
 * display, by its cookie, takes the receipt sealed for it, once, as
 * base64; 204 when none waits. A display that is not enrolled, or was
 * retired, gets 401 and its cookie is cleared. The display polls this
 * every few seconds while it waits.
 */
final class DeskDisplayReceipt
{
    public function __invoke(Request $request, CitizenDeskDisplay $displays): JsonResponse|Response
    {
        if (! DeskDisplayRequest::sameOrigin($request)) {
            return DeskDisplayRequest::json(['enrolled' => false], 403);
        }

        $cookie = $request->cookie(CitizenDeskDisplay::COOKIE);
        $token = is_string($cookie) ? $cookie : null;

        try {
            $taken = $displays->find($token) === null ? throw new DeskDisplayNotFound('Not enrolled.') : $displays->take($token);
        } catch (DeskDisplayNotFound) {
            return DeskDisplayRequest::json(['enrolled' => false], 401)->withoutCookie(CitizenDeskDisplay::COOKIE, '/');
        }

        if ($taken === null) {
            return response()->noContent()->header('Cache-Control', 'no-store, private');
        }

        return DeskDisplayRequest::json([
            'id' => $taken['id'],
            'display_id' => $taken['display_id'],
            'ephemeral_key' => base64_encode($taken['ephemeral_key']),
            'nonce' => base64_encode($taken['nonce']),
            'ciphertext' => base64_encode($taken['ciphertext']),
            'locale' => $taken['locale'],
        ], 200);
    }
}
