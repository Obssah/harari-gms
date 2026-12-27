{{-- Screen A02: "Is this the right place?" Every choice leads somewhere (brief §3.1; Q241). Header band, the public-office choice as the featured card with its picture and the way straight to filing, the other choices as a card grid, and the ways to file as tiles (ADR-0044; issue #1100). --}}
@php
    $choiceIcons = ['office' => 'building', 'corruption' => 'coin', 'danger' => 'alert', 'court' => 'scale', 'federal' => 'flag', 'rights' => 'people', 'unsure' => 'help'];
@endphp
<x-citizen.layout :title="__('file.title')">
    <div class="page-head page-head-wide">
        <div class="wrap">
            <p class="eyebrow">{{ __('file.eyebrow') }}</p>
            <h1>{{ __('file.title') }}</h1>
            <p class="page-lead">{{ __('file.lead') }}</p>
            {{-- Every filing step with a picture of its screen (issue #1249). --}}
            <p class="page-head-link"><a href="{{ route('citizen.guide') }}#guide-file" data-file="guide"><x-citizen.icon name="help" /> <span>{{ __('guide.home_link') }}</span></a></p>
        </div>
    </div>
    <div class="wrap page-body page-body-wide">
        <p class="notice notice-danger" data-file="danger">{{ __('file.danger') }} <a href="{{ route('citizen.emergency') }}">{{ __('site.emergency_link') }}</a></p>
        <ul class="routes routes-gate">
            @foreach ($choices as [$code, $to, $kind])
                @php
                    $href = match ($to) {
                        'file' => '#ways',
                        'emergency' => route('citizen.emergency'),
                        default => route('citizen.referrals', $kind === null ? [] : ['kind' => $kind]),
                    };
                @endphp
                <li class="route" data-choice="{{ $code }}">
                    @if ($code === 'office')
                        <span class="route-art"><x-citizen.spot name="write" /></span>
                    @else
                        <span class="route-icon"><x-citizen.icon :name="$choiceIcons[$code] ?? 'help'" /></span>
                    @endif
                    @if ($to === 'file')
                        <span class="route-badge">{{ __('file.here') }}</span>
                    @endif
                    <a href="{{ $href }}">{{ __('file.choice.'.$code) }}</a>
                    <p>{{ __('file.choice.'.$code.'.text') }}</p>
                    @if ($code === 'office')
                        <p class="route-go"><a class="button button-cta" href="{{ route('citizen.filing.how') }}">{{ __('file.ways.online') }} <x-citizen.icon name="arrow" /></a></p>
                    @endif
                    @if ($to === 'file' && $kind !== null)
                        <p class="route-also"><a href="{{ route('citizen.referrals', ['kind' => $kind]) }}">{{ __('file.choice.'.$code.'.also') }}</a></p>
                    @endif
                </li>
            @endforeach
        </ul>
        <section id="ways" class="ways" data-file="ways">
            <h2>{{ __('file.ways.title') }}</h2>
            <p>{{ __('file.ways.lead') }}</p>
            <ul class="way-tiles">
                <li data-way="online"><a href="{{ route('citizen.filing.how') }}">{{ __('file.ways.online') }}</a> {{ __('file.ways.online_text') }}<span class="way-icon"><x-citizen.icon name="laptop" /></span></li>
                <li data-way="hotline"><span class="way-icon"><x-citizen.icon name="phone" /></span>
                    @if ($hotlines === [])
                        {{ __('file.ways.hotline_none') }} <a href="{{ route('citizen.emergency') }}">{{ __('file.ways.numbers') }}</a>
                    @else
                        {{ __('file.ways.hotline') }}
                        @foreach ($hotlines as $line)
                            <a class="way-number" href="tel:{{ $line['number'] }}">{{ $line['number'] }}</a>@unless ($line['confirmed']) <span class="hint">({{ __('emergency.unconfirmed') }})</span>@endunless
                        @endforeach
                    @endif
                </li>
                <li data-way="walk-in">{{ __('file.ways.walk_in') }} <a href="{{ route('citizen.walk-in') }}">{{ __('walk_in.title') }}</a><span class="way-icon"><x-citizen.icon name="desk" /></span></li>
                <li data-way="paper">{{ __('file.ways.paper') }} <a href="{{ $paperForm }}">{{ __('file.ways.paper_link') }}</a><span class="way-icon"><x-citizen.icon name="print" /></span></li>
            </ul>
            <p class="hint">{{ __('file.ways.receipt') }}</p>
        </section>
        <p><a href="{{ route('citizen.home') }}">{{ __('site.home') }}</a></p>
    </div>
</x-citizen.layout>
