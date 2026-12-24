{{-- Screen A29: where to file in person, by woreda, with the days the desks are shut (Q135, Q137, Q243). Header band, each woreda with a pin and its desks as cards, the free-of-charge promise as a strip (design refresh, issue #992). --}}
<x-citizen.layout :title="__('walk_in.title')">
    <div class="page-head">
        <div class="wrap">
            <p class="eyebrow">{{ __('walk_in.eyebrow') }}</p>
            <h1>{{ __('walk_in.title') }}</h1>
            <p class="page-lead">{{ __('walk_in.lead') }}</p>
            <span class="page-head-art"><x-citizen.spot name="desk" /></span>
        </div>
    </div>
    <div class="wrap page-body">
        <p class="hint free-strip" data-walk-in="free"><x-citizen.icon name="check" />{{ __('walk_in.free') }}</p>
        @if ($closed !== [])
            <div class="notice notice-warn" data-walk-in="closed">
                <p>{{ __('walk_in.closed') }}</p>
                <ul>
                    @foreach ($closed as $day)
                        <li>{{ $day }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if ($groups === [])
            <p class="notice notice-info" data-walk-in="none">{{ __('walk_in.none') }}</p>
        @endif
        @foreach ($groups as $group)
            <section class="referral-kind" data-walk-in="woreda">
                <div class="kind-head">
                    <span class="kind-icon"><x-citizen.icon name="pin" /></span>
                    @if ($group['woreda'] === null)
                        <h2>{{ __('walk_in.regional') }}</h2>
                    @else
                        <h2 lang="{{ $group['woreda_lang'] }}">{{ $group['woreda'] }}</h2>
                    @endif
                </div>
                <ul class="referrals">
                    @foreach ($group['points'] as $point)
                        <li class="referral" data-walk-in="point">
                            <h3 lang="{{ $point['office_lang'] }}">{{ $point['office'] }}</h3>
                            <dl class="facts">
                                @if ($point['kebele'] !== null)
                                    <dt>{{ __('walk_in.kebele') }}</dt>
                                    <dd lang="{{ $point['kebele_lang'] }}">{{ $point['kebele'] }}</dd>
                                @endif
                                <dt>{{ __('walk_in.days') }}</dt>
                                <dd>{{ $point['days'] }}</dd>
                                <dt>{{ __('walk_in.open') }}</dt>
                                <dd>{{ $point['hours'] }}</dd>
                            </dl>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
        <ul class="hand-tiles hand-tiles-two">
            <li data-walk-in="paper"><span class="hand-icon"><x-citizen.icon name="print" /></span><span>{{ __('walk_in.paper') }} <a href="{{ $paperForm }}">{{ __('file.ways.paper_link') }}</a></span></li>
            <li data-pages="file"><span class="hand-icon"><x-citizen.icon name="file" /></span><span>{{ __('rights.file') }} <a href="{{ route('citizen.file') }}">{{ __('rights.file_link') }}</a></span></li>
        </ul>
    </div>
</x-citizen.layout>
