<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\CitizenDeskDisplay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /desk-display/enrol (C14; ADR-0030, proposed; issue #623): a
 * citizen display spends its one-time code and leaves the public half of
 * its key pair, as base64. It gets back its name and a token in an
 * HttpOnly, SameSite=Strict cookie, for 400 days. Only a request from the
 * display page itself is taken.
 */
final class DeskDisplayEnrol
{
    public function __invoke(Request $request, CitizenDeskDisplay $displays): JsonResponse
    {
        if (! DeskDisplayRequest::sameOrigin($request)) {
            return DeskDisplayRequest::json(['message' => __('desk_display.enrol.failed')], 403);
        }

        $code = $request->input('code');
        $key = $request->input('public_key');
        $publicKey = is_string($key) ? base64_decode($key, true) : false;

        $display = is_string($code) && is_string($publicKey) ? $displays->enrol($code, $publicKey) : null;
        if ($display === null) {
            return DeskDisplayRequest::json(['message' => __('desk_display.enrol.failed')], 422);
        }

        return DeskDisplayRequest::json(['name' => $display['name']], 201)
            ->cookie(CitizenDeskDisplay::COOKIE, $display['token'], 60 * 24 * 400, '/', null, true, true, false, 'strict');
    }
}
