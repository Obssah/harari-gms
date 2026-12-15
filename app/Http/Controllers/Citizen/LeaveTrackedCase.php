<?php

namespace App\Http\Controllers\Citizen;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * POST /{locale}/track/leave (screen A17; issue #846; Q238): the "Leave
 * now" button. The session and its proofs end at once and the browser
 * goes to the home page, so a person who shares the device finds nothing,
 * and the browser drops its cache (ClearSiteCache; issue #1040).
 */
final class LeaveTrackedCase
{
    public function __invoke(Request $request): RedirectResponse
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return ClearSiteCache::on(redirect()->route('citizen.home'));
    }
}
