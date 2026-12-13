<?php

namespace App\View\Components;

use App\Http\Support\LocalizedUrls;
use App\Support\Locale\Locales;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * The language switcher of every citizen page (screen A01; i18n.md §1):
 * the same page in each shown language, by its native name, never a flag.
 * A hidden language is listed only while the visitor is reading it, so
 * they can see where they are and leave it.
 */
final class LanguageSwitcher extends Component
{
    /** @var array<string, array{name: string, url: string, current: bool}> */
    public array $languages = [];

    public function __construct()
    {
        $current = app()->getLocale();

        foreach (LocalizedUrls::forCurrentRoute() as $locale => $url) {
            if (Locales::isHidden($locale) && $locale !== $current) {
                continue;
            }

            $this->languages[$locale] = [
                'name' => Locales::nativeName($locale),
                'url' => $url,
                'current' => $locale === $current,
            ];
        }
    }

    public function render(): View
    {
        return view('components.language-switcher');
    }
}
