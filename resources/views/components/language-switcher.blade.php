{{-- Screen A01: native names, never flags (i18n.md §1). A menu that opens on the current language's name, with no script (ADR-0044; issue #1100). --}}
@if ($languages !== [])
    @php($currentLanguage = collect($languages)->firstWhere('current', true))
    <nav class="languages" aria-label="{{ __('site.languages') }}">
        <details>
            <summary><x-citizen.icon name="globe" /> <span class="visually-hidden">{{ __('site.languages') }}:</span> <span class="languages-current">{{ $currentLanguage['name'] ?? __('site.languages') }}</span> <x-citizen.icon name="chevron-down" class="languages-chevron" /></summary>
            <ul>
                @foreach ($languages as $locale => $language)
                    <li><a href="{{ $language['url'] }}" lang="{{ $locale }}" hreflang="{{ $locale }}"@if ($language['current']) aria-current="true"@endif>{{ $language['name'] }}</a></li>
                @endforeach
            </ul>
        </details>
    </nav>
@endif
