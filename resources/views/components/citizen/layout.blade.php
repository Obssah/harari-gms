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
    {{-- Installable as an app (issue #1110; ADR-0021): the manifest in the page's language, the icons and the window colour. --}}
    <link rel="manifest" href="{{ route('citizen.manifest') }}">
    <meta name="theme-color" content="{{ \App\Http\Controllers\Citizen\AppManifest::THEME }}">
    {{-- The tab icon (issue #1161): the emblem as a drawing where the browser takes one, the small picture elsewhere. --}}
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="48x48">
    <link rel="icon" href="{{ \App\Support\Assets::url('img/emblem.svg') }}" type="image/svg+xml">
    <link rel="apple-touch-icon" href="{{ asset('icons/apple-touch-icon.png') }}">
    <meta name="apple-mobile-web-app-title" content="{{ __('site.app_short') }}">
    @if ($offline)
        {{-- Offline support (A30; issues #904, #906; Q267): the service worker that shows the offline page, a form sent with no connection held in the page until it returns, and a form being sent not sent twice (#908). Not on the offline page itself. --}}
        <script src="{{ \App\Support\Assets::url('js/citizen.js') }}" nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" defer data-sw="{{ asset('sw.js') }}?{{ http_build_query(['locales' => implode(',', \App\Support\Locale\Locales::all()), 'default' => \App\Support\Locale\Locales::default()]) }}" data-waiting="{{ __('site.outbox.waiting') }}" data-sending="{{ __('site.outbox.sending') }}" data-busy="{{ __('site.outbox.busy') }}" data-left="{{ __('site.counter.left') }}"></script>
    @endif
</head>
<body>
    {{-- The citizen pages' frame (screens A01–A30; ADR-0021): the regional emblem (ADR-0045) and a text wordmark. --}}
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
            {{-- The header as one raised bar (ADR-0044; issues #1100, #1129): the wordmark, the three tasks, the account, and the language menu; on a narrow screen the tasks and the account are behind the menu button. --}}
            <div class="header-bar">
                <a class="wordmark" href="{{ route('citizen.home') }}">
                    <x-citizen.mark />
                    <span class="wordmark-text">
                        <span class="wordmark-region">{{ __('brand.region') }}</span>
                        <span class="wordmark-name">{{ __('brand.system') }}</span>
                    </span>
                </a>
                {{-- The bar on a wide screen (issue #1129): the three tasks, each on one line, then the account (ADR-0046). A page kept for offline use shows the same links to everyone, so it says nothing about who was signed in; "Sign in" leads on to My grievances for someone who already is. --}}
                @php($here = match (true) {
                    request()->routeIs('citizen.file', 'citizen.filing.*') => 'file',
                    request()->routeIs('citizen.track', 'citizen.track.*') => 'track',
                    request()->routeIs('citizen.rights', 'citizen.page') => 'rights',
                    default => null,
                })
                <nav class="header-links" aria-label="{{ __('site.menu') }}">
                    <ul class="header-nav">
                        <li><a href="{{ route('citizen.file') }}"@if ($here === 'file') aria-current="page"@endif>{{ __('home.file') }}</a></li>
                        <li><a href="{{ route('citizen.track') }}"@if ($here === 'track') aria-current="page"@endif>{{ __('home.track') }}</a></li>
                        <li><a href="{{ route('citizen.rights') }}"@if ($here === 'rights') aria-current="page"@endif>{{ __('site.nav_rights') }}</a></li>
                    </ul>
                </nav>
                {{-- A signed-in visitor, on the pages that are never stored (SignedInHeader; issue #1143): My grievances and Sign out. Every other page shows the two links to everyone. --}}
                @php($signedIn = request()->attributes->get(\App\Http\Middleware\SignedInHeader::ATTRIBUTE) === true)
                <ul class="header-account" data-header="account">
                    @if ($signedIn)
                        <li><a class="header-create" href="{{ route('citizen.account') }}" data-header="my-grievances">{{ __('account.cases.title') }}</a></li>
                        <li>
                            <form method="post" action="{{ route('citizen.sign-out') }}" data-header="sign-out">
                                @csrf
                                <button type="submit">{{ __('account.sign_out') }}</button>
                            </form>
                        </li>
                    @else
                        <li><a href="{{ route('citizen.sign-in') }}">{{ __('site.sign_in') }}</a></li>
                        <li><a class="header-create" href="{{ route('citizen.account.create') }}">{{ __('site.create_account') }}</a></li>
                    @endif
                </ul>
                @if ($offline)
                    {{-- Shown by citizen.js only where the browser can install the site, and never inside the installed app (issue #1110). --}}
                    <button class="install-button" type="button" hidden aria-expanded="false" aria-controls="install-panel" data-install>
                        <x-citizen.icon name="download" /> <span>{{ __('site.install') }}</span>
                    </button>
                @endif
                <x-language-switcher />
                {{-- The same links behind one button where the bar has no room for them (issue #1129). It opens and closes with no script; a tap outside it closes it too. --}}
                <details class="menu" data-header="menu">
                    <summary><span class="menu-button"><span class="menu-icon" aria-hidden="true"></span> <span class="menu-word">{{ __('site.menu') }}</span></span></summary>
                    <nav class="menu-panel" aria-label="{{ __('site.menu') }}">
                        <ul class="menu-links">
                            <li><a href="{{ route('citizen.file') }}"@if ($here === 'file') aria-current="page"@endif><x-citizen.icon name="file" /> <span>{{ __('home.file') }}</span></a></li>
                            <li><a href="{{ route('citizen.track') }}"@if ($here === 'track') aria-current="page"@endif><x-citizen.icon name="track" /> <span>{{ __('home.track') }}</span></a></li>
                            <li><a href="{{ route('citizen.rights') }}"@if ($here === 'rights') aria-current="page"@endif><x-citizen.icon name="rights" /> <span>{{ __('rights.title') }}</span></a></li>
                        </ul>
                        @if ($signedIn)
                            <div class="menu-account">
                                <a class="header-create" href="{{ route('citizen.account') }}">{{ __('account.cases.title') }}</a>
                                <form method="post" action="{{ route('citizen.sign-out') }}">
                                    @csrf
                                    <button type="submit">{{ __('account.sign_out') }}</button>
                                </form>
                            </div>
                        @else
                            <p class="menu-account">
                                <a href="{{ route('citizen.sign-in') }}">{{ __('site.sign_in') }}</a>
                                <a class="header-create" href="{{ route('citizen.account.create') }}">{{ __('site.create_account') }}</a>
                            </p>
                        @endif
                    </nav>
                </details>
            </div>
            @if ($offline)
                {{-- The same offer as a strip under the bar on a phone, where the bar has no room for words (issue #1110). --}}
                <button class="install-strip" type="button" hidden aria-expanded="false" aria-controls="install-panel" data-install>
                    <x-citizen.icon name="download" /> <span>{{ __('site.install_title') }}</span>
                </button>
                <section class="install-panel" id="install-panel" hidden aria-labelledby="install-title" data-install-panel>
                    <h2 id="install-title" tabindex="-1">{{ __('site.install_title') }}</h2>
                    <p>{{ __('site.install_lead') }}</p>
                    <p class="install-privacy"><x-citizen.icon name="eye-off" /> <span>{{ __('site.install_privacy') }}</span></p>
                    <p class="install-steps" hidden data-install-ios>{{ __('site.install_ios') }}</p>
                    <p class="install-steps" hidden data-install-mac>{{ __('site.install_mac') }}</p>
                    <p class="install-actions">
                        <button class="button button-cta" type="button" hidden data-install-go>{{ __('site.install_go') }}</button>
                        <button class="button button-quiet" type="button" data-install-close>{{ __('site.install_close') }}</button>
                    </p>
                </section>
            @endif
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
            <p class="footer-brand"><x-citizen.mark /> <span><b>{{ __('brand.system') }}</b> {{ __('brand.region') }} · {{ __('brand.office') }}</span></p>
            <p class="footer-privacy"><x-citizen.icon name="rights" /> <span>{{ __('site.privacy') }}</span></p>
            <ul class="footer-links">
                <li><a href="{{ route('citizen.rights') }}">{{ __('rights.title') }}</a></li>
                <li><a href="{{ route('citizen.page', ['page' => 'privacy']) }}">{{ __('site.privacy_link') }}</a></li>
                <li><a href="{{ route('citizen.page', ['page' => 'help']) }}">{{ __('site.help_link') }}</a></li>
                <li><a href="{{ route('citizen.guide') }}" data-footer="guide">{{ __('guide.title') }}</a></li>
                <li><a href="{{ route('citizen.page', ['page' => 'accessibility']) }}">{{ __('site.accessibility_link') }}</a></li>
                @if ($statisticsShown)
                    <li><a href="{{ route('citizen.statistics') }}">{{ __('site.statistics_link') }}</a></li>
                @endif
                <li><a href="{{ route('citizen.credits') }}">{{ __('credits.title') }}</a></li>
            </ul>
        </div>
    </footer>
</body>
</html>
