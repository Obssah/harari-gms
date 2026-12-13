<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\CitizenDeskDisplay;
use App\Support\Locale\Locales;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * /{locale}/desk-display (C14; ADR-0030, proposed; issue #623; Q184): the
 * page a citizen display at a walk-in desk keeps open, in a kiosk browser.
 * Not enrolled, it asks for the one-time code; enrolled, it waits for a
 * receipt and opens it with the key its browser keeps (desk-display.js).
 * The receipt's texts come in every language, for the case's own.
 */
final class DeskDisplayPage
{
    private const RECEIPT_KEYS = ['heading', 'intro', 'clears', 'done'];

    public function __invoke(Request $request, CitizenDeskDisplay $displays): Response
    {
        $cookie = $request->cookie(CitizenDeskDisplay::COOKIE);
        $display = $displays->find(is_string($cookie) ? $cookie : null);

        $receiptTexts = [];
        foreach (Locales::all() as $locale) {
            foreach (self::RECEIPT_KEYS as $key) {
                $receiptTexts[$locale][$key] = __("desk_display.receipt.{$key}", [], $locale);
            }
        }

        return response()
            ->view('citizen.desk-display', [
                'display' => $display,
                'receiptTexts' => $receiptTexts,
            ])
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
