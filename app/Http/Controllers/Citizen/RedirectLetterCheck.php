<?php

namespace App\Http\Controllers\Citizen;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * /letters/{code} (issue #278; Q104): the address printed in a letter's QR
 * code, which carries no language. It sends the reader to the check page
 * in their language, like "/" does (i18n.md §1).
 */
final class RedirectLetterCheck
{
    public function __invoke(Request $request, string $code): RedirectResponse
    {
        return redirect('/'.RedirectToPreferredLocale::chosen($request).'/letters/'.$code, 302)
            ->header('Cache-Control', 'private, no-store')
            ->header('Vary', 'Accept-Language, Cookie');
    }
}
