{{-- Screen A02b: the emergency and hotline numbers, one tap each (Q160). --}}
<x-citizen.layout :title="__('emergency.title')" :offline="true">
    <div class="wrap">
        <h1>{{ __('emergency.title') }}</h1>
        <p>{{ __('emergency.lead') }}</p>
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
        <p><a href="{{ route('citizen.home') }}">{{ __('site.home') }}</a></p>
    </div>
</x-citizen.layout>
