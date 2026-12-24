{{-- Screen A03: where else to go, from the referral directory (D09; Q241). Header band, the search and kinds in a raised card, each kind with its icon and its places as cards (design refresh, issue #992). --}}
@php
    $kindIcons = ['anti_corruption' => 'coin', 'ombudsman' => 'flag', 'human_rights' => 'people', 'police' => 'alert', 'court' => 'scale'];
@endphp
<x-citizen.layout :title="__('referrals.title')">
    <div class="page-head">
        <div class="wrap">
            <p class="eyebrow">{{ __('referrals.eyebrow') }}</p>
            <h1>{{ __('referrals.title') }}</h1>
            <p class="page-lead">{{ __('referrals.lead') }}</p>
            <span class="page-head-art"><x-citizen.spot name="where" /></span>
        </div>
    </div>
    <div class="wrap page-body">
        <div class="finder">
        <form class="search" method="get" action="{{ route('citizen.referrals') }}" role="search" data-referrals="search">
            @if ($kind !== null)
                <input type="hidden" name="kind" value="{{ $kind }}">
            @endif
            <label for="q">{{ __('referrals.search') }}</label>
            <div class="search-row">
                <input id="q" name="q" type="search" value="{{ $search }}" maxlength="{{ $searchMax }}">
                <button class="button" type="submit">{{ __('referrals.search_send') }}</button>
            </div>
        </form>
        <nav class="kinds" aria-label="{{ __('referrals.kinds') }}">
            <ul>
                <li><a href="{{ route('citizen.referrals', $search === '' ? [] : ['q' => $search]) }}" aria-current="{{ $kind === null ? 'true' : 'false' }}">{{ __('referrals.all') }}</a></li>
                @foreach ($kinds as $code)
                    <li><a href="{{ route('citizen.referrals', array_filter(['kind' => $code, 'q' => $search])) }}" aria-current="{{ $kind === $code ? 'true' : 'false' }}">{{ __('referrals.kind.'.$code) }}</a></li>
                @endforeach
            </ul>
        </nav>
        </div>
        @if ($groups === [])
            <p class="notice notice-info" data-referrals="none">{{ __('referrals.none') }}</p>
        @endif
        @foreach ($groups as $code => $places)
            <section class="referral-kind" data-kind="{{ $code }}">
                <div class="kind-head">
                    <span class="kind-icon"><x-citizen.icon :name="$kindIcons[$code] ?? 'building'" /></span>
                    <div>
                        <h2>{{ __('referrals.kind.'.$code) }}</h2>
                        <p class="hint">{{ __('referrals.kind.'.$code.'.text') }}</p>
                    </div>
                </div>
                <ul class="referrals">
                    @foreach ($places as $place)
                        <li class="referral" data-code="{{ $place['code'] }}">
                            <h3 lang="{{ $place['name_lang'] }}">{{ $place['name'] }}</h3>
                            <dl class="facts">
                                <dt>{{ __('referrals.contact') }}</dt>
                                <dd>{{ $place['contact'] }}</dd>
                                @if ($place['hours'] !== null)
                                    <dt>{{ __('referrals.hours') }}</dt>
                                    <dd lang="{{ $place['hours_lang'] }}">{{ $place['hours'] }}</dd>
                                @endif
                            </dl>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
        <p class="notice here-tile" data-referrals="here"><span class="hand-icon"><x-citizen.icon name="file" /></span>{{ __('referrals.here') }} <a href="{{ route('citizen.file') }}">{{ __('referrals.here_link') }}</a></p>
    </div>
</x-citizen.layout>
