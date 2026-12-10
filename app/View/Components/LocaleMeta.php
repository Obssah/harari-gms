<?php

/*
 * Ported from obssa/harari-ita-portal@9b1af658d063ceaf1f88be4afb55c678c845eb97:app/View/Components/LocaleMeta.php.
 * Changes: comments cite i18n.md (port-list.md part 2).
 */

namespace App\View\Components;

use App\Http\Support\LocalizedUrls;
use App\Support\Locale\Locales;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * hreflang alternates for every language, x-default and the canonical URL
 * (i18n.md §1, §4.4).
 */
final class LocaleMeta extends Component
{
    /** @var array<string, string> */
    public array $urls;

    public ?string $default;

    public string $canonical;

    /**
     * @param  array<string, string>|null  $alternates  per-language URLs when slugs differ
     */
    public function __construct(?array $alternates = null)
    {
        // i18n.md §4.4: hidden languages are left out of hreflang.
        $this->urls = array_filter($alternates ?? LocalizedUrls::forCurrentRoute(), fn (string $locale): bool => ! Locales::isHidden($locale), ARRAY_FILTER_USE_KEY);
        $this->default = $this->urls[Locales::default()] ?? null;
        $this->canonical = $this->urls[app()->getLocale()] ?? url()->current();
    }

    public function render(): View
    {
        return view('components.locale-meta');
    }
}
