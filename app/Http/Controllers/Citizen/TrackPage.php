<?php

namespace App\Http\Controllers\Citizen;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /{locale}/track (screen A16; issue #846): the receipt code and PIN
 * form. No login, nothing remembered on the device. While the adaptive
 * proof-of-work check is on for receipts, the page loads the small
 * self-hosted script that solves it (ADR-0014; Q238).
 */
final class TrackPage
{
    public function __invoke(Request $request): Response
    {
        return response()->view('citizen.track', [
            'checkNeeded' => $request->session()->get(OpenTrackedReceipt::CHECK) === true,
        ]);
    }
}
