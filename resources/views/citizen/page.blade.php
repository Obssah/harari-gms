{{-- Screens A27 and A29: one of the site's own pages, plain text in paragraphs (Q131, Q242). --}}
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
