<?php

/*
 * Ported from obssa/harari-ita-portal@9b1af658d063ceaf1f88be4afb55c678c845eb97:app/Domain/Translation/Support/Locales.php.
 * Changes: namespace App\Support\Locale (the domain layer stays free of
 * HTTP, architecture.md §4.1); languages, default, native names, fallbacks and the hidden list
 * come from config/gms.php, not config/portal.php and SiteSettings; the
 * admin-setting default resolver is removed (the GMS has no site settings);
 * the cookie is gms_locale; fromAcceptLanguage() can leave hidden languages
 * out (port-list.md part 2; i18n.md §1, §2, §4.4).
 */

namespace App\Support\Locale;

use Illuminate\Http\Request;

/**
 * The GMS languages and how a visitor's language is chosen (i18n.md §1):
 * URL, then cookie, then Accept-Language, then default.
 */
final class Locales
{
    /** Remembers the visitor's language choice for one year. It holds the language only, no identifier. */
    public const COOKIE = 'gms_locale';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return array_values(array_map('strval', (array) config('gms.locales')));
    }

    /**
     * The languages offered to visitors (i18n.md §4.4): all but those hidden until their strings are approved.
     * English and the default language are never hidden. Hidden languages still answer at their address, without
     * being offered or indexed.
     *
     * @return list<string>
     */
    public static function shown(): array
    {
        $hidden = self::hidden();

        return array_values(array_filter(self::all(), fn (string $locale): bool => ! in_array($locale, $hidden, true)));
    }

    /**
     * @return list<string>
     */
    public static function hidden(): array
    {
        $hidden = (array) config('gms.hidden_locales', []);
        $keep = ['en', self::default()];

        return array_values(array_filter(array_map('strval', $hidden), fn (string $locale): bool => in_array($locale, self::all(), true) && ! in_array($locale, $keep, true)));
    }

    public static function isHidden(string $locale): bool
    {
        return in_array($locale, self::hidden(), true);
    }

    public static function default(): string
    {
        $configured = (string) config('gms.default_locale');

        return self::isSupported($configured) ? $configured : self::all()[0];
    }

    public static function isSupported(?string $locale): bool
    {
        return $locale !== null && in_array($locale, self::all(), true);
    }

    public static function nativeName(string $locale): string
    {
        return (string) (config("gms.locale_names.{$locale}") ?? $locale);
    }

    /**
     * Locales to try, in order, for a missing string.
     *
     * @return list<string>
     */
    public static function fallbackChain(string $locale): array
    {
        $chain = (array) config("gms.locale_fallbacks.{$locale}", [$locale]);
        $chain[] = (string) config('app.fallback_locale', 'en');

        return array_values(array_unique(array_map('strval', [$locale, ...$chain])));
    }

    /**
     * Best supported locale for an Accept-Language header, honouring q-values
     * and matching regional tags such as am-ET to am. With $shownOnly, a
     * hidden language is never picked: the browser's wish is not a choice.
     */
    public static function fromAcceptLanguage(?string $header, bool $shownOnly = false): ?string
    {
        $allowed = $shownOnly ? self::shown() : self::all();

        if ($header === null || trim($header) === '') {
            return null;
        }

        $candidates = [];
        foreach (explode(',', $header) as $position => $part) {
            $pieces = array_map('trim', explode(';', $part));
            $tag = strtolower($pieces[0]);
            if ($tag === '' || $tag === '*') {
                continue;
            }

            $quality = 1.0;
            foreach (array_slice($pieces, 1) as $param) {
                if (str_starts_with($param, 'q=')) {
                    $quality = (float) substr($param, 2);
                }
            }
            if ($quality <= 0) {
                continue;
            }

            $primary = explode('-', str_replace('_', '-', $tag))[0];
            if (in_array($primary, $allowed, true)) {
                // Earlier entries win ties, as browsers list preferences in order.
                $candidates[] = ['locale' => $primary, 'q' => $quality, 'pos' => $position];
            }
        }

        usort($candidates, fn (array $a, array $b): int => [$b['q'], $a['pos']] <=> [$a['q'], $b['pos']]);

        return $candidates[0]['locale'] ?? null;
    }

    /**
     * The language for a request that did not go through the locale routes
     * (error pages, maintenance): the URL prefix, then the cookie, then the
     * browser, then the default.
     */
    public static function fromRequest(Request $request): string
    {
        $prefix = strtolower((string) $request->segment(1));
        if (self::isSupported($prefix)) {
            return $prefix;
        }

        $cookie = $request->cookies->get(self::COOKIE);
        if (is_string($cookie) && self::isSupported($cookie)) {
            return $cookie;
        }

        return self::fromAcceptLanguage($request->header('Accept-Language')) ?? self::default();
    }
}
