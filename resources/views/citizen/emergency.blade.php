{{-- Screen A02b: the emergency and hotline numbers, one tap each (Q160). Header band, the numbers as large cards and the other ways to get help as tiles (design refresh, issue #992). --}}
<x-citizen.layout :title="__('emergency.title')">
    <div class="page-head">
        <div class="wrap">
            <p class="eyebrow eyebrow-danger">{{ __('emergency.eyebrow') }}</p>
            <h1>{{ __('emergency.title') }}</h1>
            <p class="page-lead">{{ __('emergency.lead') }}</p>
            <span class="page-head-art"><x-citizen.spot name="call" /></span>
        </div>
    </div>
    <div class="wrap page-body">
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
        <section class="hand" aria-labelledby="hand-title">
            <h2 id="hand-title">{{ __('emergency.other') }}</h2>
            <ul class="hand-tiles">
                <li data-pages="file"><span class="hand-icon"><x-citizen.icon name="file" /></span><span>{{ __('rights.file') }} <a href="{{ route('citizen.file') }}">{{ __('rights.file_link') }}</a></span></li>
                <li data-pages="where-else"><span class="hand-icon"><x-citizen.icon name="flag" /></span><span><a href="{{ route('citizen.referrals') }}">{{ __('referrals.title') }}</a></span></li>
                <li data-pages="walk-in"><span class="hand-icon"><x-citizen.icon name="desk" /></span><span>{{ __('rights.walk_in') }} <a href="{{ route('citizen.walk-in') }}">{{ __('walk_in.title') }}</a></span></li>
            </ul>
        </section>
        <p><a href="{{ route('citizen.home') }}">{{ __('site.home') }}</a></p>
    </div>
</x-citizen.layout>
