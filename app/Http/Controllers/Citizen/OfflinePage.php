<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Directory\CitizenDirectory;
use Illuminate\Http\Response;

/**
 * /{locale}/offline (screen A30; issue #904; Q267): the page the citizen
 * site's service worker shows when a page cannot be opened for want of a
 * connection. It says so, offers to try again, and gives the emergency
 * and hotline numbers as tel: links, since a call needs no internet.
 *
 * The service worker fetches it without cookies when it installs, so it
 * holds nothing about a visitor; the numbers are as they were then.
 */
final class OfflinePage
{
    public function __invoke(CitizenDirectory $directory): Response
    {
        return response()->view('citizen.offline', ['lines' => EmergencyPage::lines($directory)]);
    }
}
