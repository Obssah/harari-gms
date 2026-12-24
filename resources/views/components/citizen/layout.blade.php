@props(['title' => null, 'hero' => false, 'band' => false, 'offline' => true])
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@if ($title){{ $title }} · @endif{{ __('brand.system') }}</title>
    <link rel="stylesheet" href="{{ \App\Support\Assets::url('css/citizen.css') }}">
    {{-- The page language's regular font, fetched with the stylesheet rather than after it (ADR-0021 speed budget; issue #910). --}}
    <link rel="preload" href="{{ asset(in_array(app()->getLocale(), ['am', 'har'], true) ? 'fonts/noto-sans-ethiopic-ethiopic-400-normal.woff2' : 'fonts/noto-sans-latin-400-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
    <x-locale-meta />
    @if ($offline)
        {{-- Offline support (A30; issues #904, #906; Q267): the service worker that shows the offline page, a form sent with no connection held in the page until it returns, and a form being sent not sent twice (#908). Not on the offline page itself. --}}
        <script src="{{ \App\Support\Assets::url('js/citizen.js') }}" nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" defer data-sw="{{ asset('sw.js') }}?{{ http_build_query(['locales' => implode(',', \App\Support\Locale\Locales::all()), 'default' => \App\Support\Locale\Locales::default()]) }}" data-waiting="{{ __('site.outbox.waiting') }}" data-sending="{{ __('site.outbox.sending') }}" data-busy="{{ __('site.outbox.busy') }}" data-left="{{ __('site.counter.left') }}"></script>
    @endif
</head>
<body>
    {{-- The citizen pages' frame (screens A01–A30; ADR-0021): the site's own mark and a text wordmark; the regional emblem waits for permission (Q02). --}}
    <a class="skip" href="#main">{{ __('site.skip') }}</a>
    @if (app()->environment('staging') && config('gms.test_banner'))
        {{-- ADR-0040: staging is open to anyone with the address, so every page says it is a test; GMS_TEST_BANNER=false turns it off (ADR-0041). --}}
        <p class="test-banner" role="note">{{ __('site.test_banner') }}</p>
    @endif
    <aside class="danger-strip" aria-label="{{ __('site.danger_region') }}">
        <div class="wrap">
            <p>{{ __('site.danger') }} <a href="{{ route('citizen.emergency') }}">{{ __('site.emergency_link') }}</a></p>
        </div>
    </aside>
    <header class="site-header">
        <div class="wrap">
            {{-- The header as one raised bar (ADR-0044; issue #1100): the wordmark, the two places a returning visitor wants, and the language menu. --}}
            <div class="header-bar">
                <a class="wordmark" href="{{ route('citizen.home') }}">
                    <x-citizen.mark />
                    <span class="wordmark-text">
                        <span class="wordmark-region">{{ __('brand.region') }}</span>
                        <span class="wordmark-name">{{ __('brand.system') }}</span>
                    </span>
                </a>
                <ul class="header-nav">
                    <li><a href="{{ route('citizen.track') }}">{{ __('home.track') }}</a></li>
                    <li><a href="{{ route('citizen.rights') }}">{{ __('rights.title') }}</a></li>
                </ul>
                <x-language-switcher />
            </div>
        </div>
    </header>
    <main id="main" data-site="citizen" @class(['has-hero' => $hero, 'has-band' => $band])>
        {{-- The words a form held when the citizen's time ran out (issue #902; Q266), shown once. --}}
        @php($keptWords = \App\Http\Support\KeptWords::shown(request()))
        @if ($keptWords !== [])
            <div class="wrap narrow kept-wrap"><x-citizen.kept-words :texts="$keptWords" /></div>
        @endif
        {{ $slot }}
    </main>
    <footer class="site-footer">
        <div class="wrap">
            <p class="footer-brand"><x-citizen.mark /> <span><b>{{ __('brand.system') }}</b> {{ __('brand.region') }}</span></p>
            <p class="footer-privacy"><x-citizen.icon name="rights" /> <span>{{ __('site.privacy') }}</span></p>
            <ul class="footer-links">
                <li><a href="{{ route('citizen.rights') }}">{{ __('rights.title') }}</a></li>
                <li><a href="{{ route('citizen.page', ['page' => 'privacy']) }}">{{ __('site.privacy_link') }}</a></li>
                <li><a href="{{ route('citizen.page', ['page' => 'help']) }}">{{ __('site.help_link') }}</a></li>
                <li><a href="{{ route('citizen.page', ['page' => 'accessibility']) }}">{{ __('site.accessibility_link') }}</a></li>
                @if ($statisticsShown)
                    <li><a href="{{ route('citizen.statistics') }}">{{ __('site.statistics_link') }}</a></li>
                @endif
            </ul>
        </div>
    </footer>
</body>
</html>
