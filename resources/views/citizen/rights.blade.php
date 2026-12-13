{{-- Screen A27: your rights and policies, and help (A29), as approved in the admin console (Q131, Q242). --}}
<x-citizen.layout :title="__('rights.title')">
    <div class="wrap narrow">
        <h1>{{ __('rights.title') }}</h1>
        <p>{{ __('rights.lead') }}</p>
        @if ($pages === [])
            <p class="notice notice-info" data-pages="none">{{ __('rights.none') }}</p>
        @else
            <ul class="routes" data-pages="list">
                @foreach ($pages as $page)
                    <li class="route" data-page="{{ $page['page'] }}">
                        <a href="{{ route('citizen.page', ['page' => $page['page']]) }}" lang="{{ $page['lang'] }}">{{ $page['title'] }}</a>
                    </li>
                @endforeach
            </ul>
        @endif
        <p data-pages="walk-in">{{ __('rights.walk_in') }} <a href="{{ route('citizen.walk-in') }}">{{ __('walk_in.title') }}</a></p>
        <p class="notice notice-info" data-pages="file">{{ __('rights.file') }} <a href="{{ route('citizen.file') }}">{{ __('rights.file_link') }}</a></p>
    </div>
</x-citizen.layout>
