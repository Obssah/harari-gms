<?php

namespace App\Actions\Translation;

use App\Support\Locale\Locales;
use App\Support\Translation\PluralForms;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use JsonException;

/**
 * The mobile app's strings for one locale (issue #108; i18n.md §5), served
 * at GET /api/v1/i18n/{locale}. They come from the same lang files as the
 * sites, so the app never holds a string the server does not.
 *
 * - Only keys under app., common., push. and api.
 * - Each resolved through the locale's fallback chain (har → am → en), an
 *   empty string counting as missing, as on the sites.
 * - Placeholders as {{name}} instead of :name.
 * - Two-form plurals ("a|b") as key_one and key_other; strings with
 *   Laravel ranges stay as they are.
 */
final class AppStrings
{
    public const PREFIXES = ['app', 'common', 'push', 'api'];

    /**
     * @return array{meta: array{locale: string, exported_at: string, hash: string}, strings: array<string, string>}
     *
     * @throws JsonException
     */
    public function handle(string $locale, ?string $langDirectory = null): array
    {
        if (! Locales::isSupported($locale)) {
            throw new InvalidArgumentException("Unknown locale {$locale}.");
        }

        $directory = $langDirectory ?? lang_path();
        $english = $this->read("{$directory}/en.json");
        $files = [];
        $newest = (int) filemtime("{$directory}/en.json");

        foreach (Locales::fallbackChain($locale) as $chained) {
            $path = "{$directory}/{$chained}.json";
            if (is_file($path)) {
                $files[$chained] = $this->read($path);
                $newest = max($newest, (int) filemtime($path));
            }
        }

        $strings = [];
        foreach ($english as $key => $source) {
            if (! in_array(strstr($key, '.', true), self::PREFIXES, true)) {
                continue;
            }

            $text = $source;
            foreach ($files as $file) {
                if (($file[$key] ?? '') !== '') {
                    $text = $file[$key];
                    break;
                }
            }

            foreach (self::units($key, $source, $text) as $unit => $value) {
                $strings[$unit] = self::placeholders($value);
            }
        }

        return [
            'meta' => [
                'locale' => $locale,
                'exported_at' => CarbonImmutable::createFromTimestamp($newest)->toIso8601ZuluString(),
                'hash' => hash('sha256', json_encode([$locale, $strings], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
            ],
            'strings' => $strings,
        ];
    }

    /**
     * Laravel's :name placeholders in i18next's {{name}} form.
     */
    public static function placeholders(string $text): string
    {
        return (string) preg_replace('/:([A-Za-z_][A-Za-z0-9_]*)/', '{{$1}}', $text);
    }

    /**
     * @return array<string, string> the app's key(s) for one string
     */
    private static function units(string $key, string $english, string $text): array
    {
        $forms = PluralForms::split($english);
        if (count($forms) !== 2 || $forms[0]['name'] !== 'one') {
            return [$key => $text];
        }

        $translated = PluralForms::splitTranslation($english, $text);

        return [
            "{$key}_one" => $translated['one'] ?? $forms[0]['text'],
            "{$key}_other" => $translated['other'] ?? $forms[1]['text'],
        ];
    }

    /**
     * @return array<string, string>
     *
     * @throws JsonException
     */
    private function read(string $path): array
    {
        /** @var array<string, string> $data */
        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        return $data;
    }
}
