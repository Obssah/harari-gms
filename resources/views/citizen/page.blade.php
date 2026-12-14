{{-- Screens A27 and A29: one of the site's own pages, plain text in paragraphs (Q131, Q242), and on the accessibility page how to make text larger and contrast stronger (issue #900; Q265). --}}
<x-citizen.layout :title="$page === null ? __('rights.title') : $page['title']">
    <div class="wrap narrow">
        @if ($page === null)
            <h1>{{ __('rights.title') }}</h1>
            <p class="notice notice-warn" role="alert" data-page="missing">{{ __('api.pages.not_found') }}</p>
        @else
            <article class="page-text" lang="{{ $page['lang'] }}" data-page="{{ $page['page'] }}">
                <h1>{{ $page['title'] }}</h1>
                @foreach ($page['paragraphs'] as $paragraph)
                    <p>{{ $paragraph }}</p>
                @endforeach
            </article>
            @if ($page['page'] === 'accessibility')
                {{-- A29 (issue #900; Q265): the site keeps no display setting; the device's own do the work. --}}
                <section class="display-help" data-page="display">
                    <h2>{{ __('rights.display.title') }}</h2>
                    <p>{{ __('rights.display.zoom') }}</p>
                    <p>{{ __('rights.display.contrast') }}</p>
                </section>
            @endif
            @if ($page['lang'] !== app()->getLocale())
                <p class="notice notice-info" data-page="language">{{ __('rights.not_translated') }}</p>
            @endif
            <p class="hint" data-page="approved">{{ __('rights.approved', ['date' => $page['approved']]) }}</p>
        @endif
        @if ($pages !== [])
            <nav class="page-list" aria-label="{{ __('rights.other') }}">
                <h2>{{ __('rights.other') }}</h2>
                <ul>
                    @foreach ($pages as $other)
                        <li><a href="{{ route('citizen.page', ['page' => $other['page']]) }}" lang="{{ $other['lang'] }}">{{ $other['title'] }}</a></li>
                    @endforeach
                </ul>
            </nav>
        @endif
        <p><a href="{{ route('citizen.rights') }}">{{ __('rights.all') }}</a></p>
    </div>
</x-citizen.layout>
