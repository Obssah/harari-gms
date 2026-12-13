{{-- Screen A29: where to file in person, by woreda, with the days the desks are shut (Q135, Q137, Q243). --}}
<x-citizen.layout :title="__('walk_in.title')">
    <div class="wrap narrow">
        <h1>{{ __('walk_in.title') }}</h1>
        <p>{{ __('walk_in.lead') }}</p>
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
                @if ($group['woreda'] === null)
                    <h2>{{ __('walk_in.regional') }}</h2>
                @else
                    <h2 lang="{{ $group['woreda_lang'] }}">{{ $group['woreda'] }}</h2>
                @endif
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
        <p class="hint" data-walk-in="free">{{ __('walk_in.free') }}</p>
        <p data-walk-in="paper">{{ __('walk_in.paper') }} <a href="{{ $paperForm }}">{{ __('file.ways.paper_link') }}</a></p>
        <p><a href="{{ route('citizen.file') }}">{{ __('rights.file_link') }}</a></p>
    </div>
</x-citizen.layout>
