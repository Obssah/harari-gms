<?php

namespace App\Http\Controllers\Citizen;

use Illuminate\Http\JsonResponse;

/**
 * /{locale}/manifest.webmanifest (issue #1110; ADR-0021 "installable"):
 * what a phone or computer needs to install the citizen site as an app.
 * The installed app is the same site in its own window, opening on the
 * home page in the page's language; it adds no data about anyone. One id
 * for every language, so installing from another language is the same
 * app. Served without a session, like the offline page's assets, so the
 * browser's request sets no cookie.
 */
final class AppManifest
{
    /** The installed app's colours: the header's teal, the page's sand. */
    public const THEME = '#073F43';

    public const BACKGROUND = '#F6F3EA';

    public function __invoke(): JsonResponse
    {
        $locale = app()->getLocale();

        return response()->json([
            'id' => '/',
            'name' => self::text('brand.region').' · '.self::text('brand.system'),
            'short_name' => self::text('site.app_short'),
            'description' => self::text('home.lead'),
            'lang' => $locale,
            'dir' => 'ltr',
            'start_url' => '/'.$locale,
            'scope' => '/',
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => self::BACKGROUND,
            'theme_color' => self::THEME,
            'icons' => [
                ['src' => asset('icons/icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => asset('icons/icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => asset('icons/icon-maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], 200, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'public, max-age=3600',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function text(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : $key;
    }
}
