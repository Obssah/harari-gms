{{-- Screen A01: native names, never flags (i18n.md §1). --}}
@if ($languages !== [])
    <nav class="languages" aria-label="{{ __('site.languages') }}">
        <ul>
            @foreach ($languages as $locale => $language)
                <li><a href="{{ $language['url'] }}" lang="{{ $locale }}" hreflang="{{ $locale }}"@if ($language['current']) aria-current="true"@endif>{{ $language['name'] }}</a></li>
            @endforeach
        </ul>
    </nav>
@endif
