<?php

namespace App\Filament\Auth;

use Filament\Auth\Http\Responses\LogoutResponse;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Filament's answer to a sign-out, with Clear-Site-Data (ASVS V14.3.1;
 * asvs-verification.md V14.3; issue #749): the browser drops what it
 * kept for the staff site (its cache, its cookies and its storage), so a
 * page or a draft from the session cannot be read back from a shared
 * computer. Both panels sign out through it.
 */
final class SignOutResponse extends LogoutResponse
{
    public const CLEAR_SITE_DATA = '"cache", "cookies", "storage"';

    public function toResponse($request): RedirectResponse|Redirector
    {
        $response = parent::toResponse($request);

        if ($response instanceof RedirectResponse) {
            $response->headers->set('Clear-Site-Data', self::CLEAR_SITE_DATA);
        }

        return $response;
    }
}
