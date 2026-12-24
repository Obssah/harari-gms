{{-- Screens A27 and A29: one of the site's own pages, plain text in paragraphs, headings and lists (Q131, Q242; issue #1112), and on the accessibility page how to make text larger and contrast stronger (issue #900; Q265). A reading card on the band, with the other pages beside it (design refresh, issue #990). --}}
<x-citizen.layout :title="$page === null ? __('rights.title') : $page['title']" :band="true">
    <div class="wrap doc">
        <p class="doc-back"><a href="{{ route('citizen.rights') }}"><x-citizen.icon name="arrow" />{{ __('rights.all') }}</a></p>
        <div class="doc-grid">
            <div class="doc-card">
                @if ($page === null)
                    <h1>{{ __('rights.title') }}</h1>
                    <p class="notice notice-warn" role="alert" data-page="missing">{{ __('api.pages.not_found') }}</p>
                @else
                    <span class="card-icon"><x-citizen.page-icon :page="$page['page']" /></span>
                    <article class="page-text" lang="{{ $page['lang'] }}" data-page="{{ $page['page'] }}">
                        <h1>{{ $page['title'] }}</h1>
                        @foreach ($page['blocks'] as $block)
                            @if ($block['kind'] === 'h2')
                                <h2>{{ $block['text'] }}</h2>
                            @elseif ($block['kind'] === 'ul')
                                <ul>
                                    @foreach ($block['items'] as $item)
                                        <li>{{ $item }}</li>
                                    @endforeach
                                </ul>
                            @else
                                <p>{{ $block['text'] }}</p>
                            @endif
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
                    @if ($page['built_in'])
                        {{-- No approved version yet: the text that ships with the code, and the day it was checked (issue #1116). --}}
                        <p class="hint doc-approved" data-page="built-in"><x-citizen.icon name="check" />{{ __('rights.built_in', ['date' => $page['approved']]) }}</p>
                    @else
                        <p class="hint doc-approved" data-page="approved"><x-citizen.icon name="check" />{{ __('rights.approved', ['date' => $page['approved']]) }}</p>
                    @endif
                @endif
            </div>
            @if ($pages !== [])
                <nav class="page-list doc-side" aria-label="{{ __('rights.other') }}">
                    <h2>{{ __('rights.other') }}</h2>
                    <ul>
                        @foreach ($pages as $other)
                            <li><span class="doc-side-icon"><x-citizen.page-icon :page="$other['page']" /></span><a href="{{ route('citizen.page', ['page' => $other['page']]) }}" lang="{{ $other['lang'] }}">{{ $other['title'] }}</a></li>
                        @endforeach
                    </ul>
                </nav>
            @endif
        </div>
    </div>
</x-citizen.layout>
