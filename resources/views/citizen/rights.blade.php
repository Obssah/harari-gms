{{-- Screen A27: your rights and policies, and help (A29), as approved in the admin console (Q131, Q242). Header band, a card for each page and the ways to get a hand (design refresh, issue #990). --}}
<x-citizen.layout :title="__('rights.title')">
    <div class="page-head">
        <div class="wrap">
            <p class="eyebrow">{{ __('rights.eyebrow') }}</p>
            <h1>{{ __('rights.title') }}</h1>
            <p class="page-lead">{{ __('rights.lead') }}</p>
            <span class="page-head-art"><x-citizen.spot name="rights" /></span>
        </div>
    </div>
    <div class="wrap page-body">
        @if ($pages === [])
            <p class="notice notice-info" data-pages="none">{{ __('rights.none') }}</p>
        @else
            <ul class="routes page-cards" data-pages="list">
                @foreach ($pages as $page)
                    <li class="route" data-page="{{ $page['page'] }}">
                        <span class="route-icon"><x-citizen.page-icon :page="$page['page']" /></span>
                        <a href="{{ route('citizen.page', ['page' => $page['page']]) }}" lang="{{ $page['lang'] }}">{{ $page['title'] }}</a>
                        <p>{{ __('rights.blurb.'.$page['page']) }}</p>
                    </li>
                @endforeach
            </ul>
        @endif
        <section class="hand" aria-labelledby="hand-title">
            <h2 id="hand-title">{{ __('rights.hand') }}</h2>
            <ul class="hand-tiles">
                <li data-pages="walk-in"><span class="hand-icon"><x-citizen.icon name="desk" /></span><span>{{ __('rights.walk_in') }} <a href="{{ route('citizen.walk-in') }}">{{ __('walk_in.title') }}</a></span></li>
                <li data-pages="call"><span class="hand-icon"><x-citizen.icon name="phone" /></span><span>{{ __('rights.call') }} <a href="{{ route('citizen.emergency') }}">{{ __('site.emergency_link') }}</a></span></li>
                <li data-pages="file"><span class="hand-icon"><x-citizen.icon name="file" /></span><span>{{ __('rights.file') }} <a href="{{ route('citizen.file') }}">{{ __('rights.file_link') }}</a></span></li>
            </ul>
            {{-- The step-by-step guide (issue #1249). --}}
            <p class="notice here-tile guide-tile" data-pages="guide"><span class="hand-icon"><x-citizen.icon name="help" /></span><span>{{ __('guide.hand') }} <a href="{{ route('citizen.guide') }}">{{ __('guide.hand_link') }}</a></span></p>
        </section>
    </div>
</x-citizen.layout>
