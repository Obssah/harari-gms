{{-- Screen A02: "Is this the right place?", redesigned (ADR-0042; audit F3). The common case first, with the one button that starts filing; then the matters for other bodies as a plain list, each leading somewhere (brief §3.1; Q241); then the other ways to file. A way that cannot be shown is left out. --}}
<x-citizen.layout :title="__('file.title')">
    <div class="page-head">
        <div class="wrap">
            <h1>{{ __('file.title') }}</h1>
            <p class="page-lead">{{ __('file.lead.short') }}</p>
        </div>
    </div>
    <div class="wrap page-body">
        <section class="start" data-file="start" aria-labelledby="start-title">
            <h2 id="start-title">{{ __('file.start.title') }}</h2>
            <p>{{ __('file.start.text') }}</p>
            <p class="start-action"><a class="button" href="{{ route('citizen.filing.what') }}" data-way="online">{{ __('file.start.button') }}</a></p>
            <p class="hint">{{ __('file.ways.online_text') }}</p>
        </section>
        <section class="elsewhere" data-file="elsewhere" aria-labelledby="elsewhere-title">
            <h2 id="elsewhere-title">{{ __('file.else.title') }}</h2>
            <p>{{ __('file.else.lead') }}</p>
            <ul class="link-list">
                @foreach ($choices as [$code, $to, $kind])
                    @php
                        $href = $to === 'emergency' ? route('citizen.emergency') : route('citizen.referrals', $kind === null ? [] : ['kind' => $kind]);
                    @endphp
                    <li data-choice="{{ $code }}"><a href="{{ $href }}">{{ __('file.choice.'.$code) }}</a> <span>{{ __('file.choice.'.$code.($code === 'corruption' ? '.else' : '.text')) }}</span></li>
                @endforeach
            </ul>
        </section>
        <section id="ways" class="ways" data-file="ways" aria-labelledby="ways-title">
            <h2 id="ways-title">{{ __('file.ways.other') }}</h2>
            <ul class="way-list">
                @if ($hotlines !== [])
                    <li data-way="hotline">{{ __('file.ways.hotline') }}
                        @foreach ($hotlines as $line)
                            <a class="way-number" href="tel:{{ $line['number'] }}">{{ $line['number'] }}</a>@unless ($line['confirmed']) <span class="hint">({{ __('emergency.unconfirmed') }})</span>@endunless
                        @endforeach
                    </li>
                @endif
                <li data-way="walk-in">{{ __('file.ways.walk_in') }} <a href="{{ route('citizen.walk-in') }}">{{ __('walk_in.title') }}</a></li>
                <li data-way="paper">{{ __('file.ways.paper') }} <a href="{{ $paperForm }}">{{ __('file.ways.paper_link') }}</a></li>
            </ul>
            <p class="hint">{{ __('file.ways.receipt') }}</p>
        </section>
    </div>
</x-citizen.layout>
