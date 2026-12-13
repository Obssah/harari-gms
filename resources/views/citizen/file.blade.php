{{-- Screen A02: "Is this the right place?" Every choice leads somewhere (brief §3.1; Q241). --}}
<x-citizen.layout :title="__('file.title')">
    <div class="wrap narrow">
        <h1>{{ __('file.title') }}</h1>
        <p>{{ __('file.lead') }}</p>
        <p class="notice notice-danger" data-file="danger">{{ __('file.danger') }} <a href="{{ route('citizen.emergency') }}">{{ __('site.emergency_link') }}</a></p>
        <ul class="routes">
            @foreach ($choices as [$code, $to, $kind])
                @php
                    $href = match ($to) {
                        'file' => '#ways',
                        'emergency' => route('citizen.emergency'),
                        default => route('citizen.referrals', $kind === null ? [] : ['kind' => $kind]),
                    };
                @endphp
                <li class="route" data-choice="{{ $code }}">
                    <a href="{{ $href }}">{{ __('file.choice.'.$code) }}</a>
                    <p>{{ __('file.choice.'.$code.'.text') }}</p>
                    @if ($to === 'file' && $kind !== null)
                        <p class="route-also"><a href="{{ route('citizen.referrals', ['kind' => $kind]) }}">{{ __('file.choice.'.$code.'.also') }}</a></p>
                    @endif
                </li>
            @endforeach
        </ul>
        <section id="ways" class="ways" data-file="ways">
            <h2>{{ __('file.ways.title') }}</h2>
            <p>{{ __('file.ways.lead') }}</p>
            <ul>
                <li data-way="online"><a href="{{ route('citizen.filing.how') }}">{{ __('file.ways.online') }}</a> {{ __('file.ways.online_text') }}</li>
                <li data-way="hotline">
                    @if ($hotlines === [])
                        {{ __('file.ways.hotline_none') }} <a href="{{ route('citizen.emergency') }}">{{ __('file.ways.numbers') }}</a>
                    @else
                        {{ __('file.ways.hotline') }}
                        @foreach ($hotlines as $line)
                            <a class="way-number" href="tel:{{ $line['number'] }}">{{ $line['number'] }}</a>@unless ($line['confirmed']) <span class="hint">({{ __('emergency.unconfirmed') }})</span>@endunless
                        @endforeach
                    @endif
                </li>
                <li data-way="walk-in">{{ __('file.ways.walk_in') }} <a href="{{ route('citizen.walk-in') }}">{{ __('walk_in.title') }}</a></li>
                <li data-way="paper">{{ __('file.ways.paper') }} <a href="{{ $paperForm }}">{{ __('file.ways.paper_link') }}</a></li>
            </ul>
            <p class="hint">{{ __('file.ways.receipt') }}</p>
        </section>
        <p><a href="{{ route('citizen.home') }}">{{ __('site.home') }}</a></p>
    </div>
</x-citizen.layout>
