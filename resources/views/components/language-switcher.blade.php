{{-- Screen A01: native names, never flags (i18n.md §1). One control in the header row on every width (ADR-0042): it opens without script, and says the language being read. --}}
@if ($languages !== [])
    @php
        $currentLanguage = collect($languages)->firstWhere('current', true)['name'] ?? '';
    @endphp
    <nav class="languages" aria-label="{{ __('site.languages') }}">
        <details>
            <summary><x-citizen.icon name="globe" /> <span class="visually-hidden">{{ __('site.languages') }}:</span> <span lang="{{ app()->getLocale() }}">{{ $currentLanguage }}</span> <x-citizen.icon name="chevron" class="languages-chevron" /></summary>
            <ul>
                @foreach ($languages as $locale => $language)
                    <li><a href="{{ $language['url'] }}" lang="{{ $locale }}" hreflang="{{ $locale }}"@if ($language['current']) aria-current="true"@endif>{{ $language['name'] }}</a></li>
                @endforeach
            </ul>
        </details>
    </nav>
@endif
