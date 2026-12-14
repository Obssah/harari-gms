{{-- Screen A30: no connection (issue #904; Q267). The service worker keeps this page and shows it; it holds nothing about the visitor. --}}
<x-citizen.layout :title="__('site.offline.title')" :offline="false">
    <div class="wrap" data-offline="page">
        <h1>{{ __('site.offline.title') }}</h1>
        <p>{{ __('site.offline.text') }}</p>
        {{-- An empty address is the page that could not be opened: the worker shows this page in its place. --}}
        <p class="offline-again"><a class="button" href="" data-offline="again">{{ __('site.offline.again') }}</a></p>
        <h2>{{ __('site.offline.calls') }}</h2>
        @if ($lines === [])
            <p class="notice notice-warn" data-lines="none">{{ __('emergency.none') }}</p>
        @else
            <ul class="lines">
                @foreach ($lines as $line)
                    <li>
                        <a @class(['line', 'line-gms' => ! $line['emergency']]) href="tel:{{ $line['number'] }}" data-kind="{{ $line['kind'] }}">
                            <span class="line-name">{{ $line['label'] }}</span>
                            <span class="line-number">{{ $line['number'] }}</span>
                            @unless ($line['confirmed'])
                                <span class="line-unconfirmed">{{ __('emergency.unconfirmed') }}</span>
                            @endunless
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</x-citizen.layout>
