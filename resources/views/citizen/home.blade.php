{{-- Screen A01 (Home): file and track from the hero, what the site promises, Harar, and the way to the rights pages. The warm app look (ADR-0044) with the photographs ADR-0045 allows: the wall of Harar Jugol behind the hero, and a band about the city (issue #1131). --}}
<x-citizen.layout :hero="true" :title="__('home.title')">
    <section class="hero hero-photo">
        {{-- The wall of Harar Jugol, under the site's teal so the words stay readable. Decorative: its credit is the line below the hero's words. --}}
        <x-citizen.photo class="hero-backdrop" name="wall" sizes="(max-width: 48rem) 60vw, 100vw" :lazy="false" />
        <div class="wrap hero-grid">
            <div class="hero-text">
                <p class="eyebrow">{{ __('brand.office') }} · {{ __('home.eyebrow') }}</p>
                <h1>{{ __('home.headline') }} <span class="hero-mark">{{ __('home.headline_mark') }}</span></h1>
                <p class="hero-lead">{{ __('home.lead') }}</p>
                <p class="hero-actions">
                    <a class="button button-cta" data-task="file" href="{{ route('citizen.file') }}">{{ __('home.file') }} <x-citizen.icon name="arrow" /></a>
                    <a class="button button-ghost" data-task="track" href="{{ route('citizen.track') }}"><x-citizen.icon name="track" /> {{ __('home.track') }}</a>
                </p>
                <p class="hero-account">{{ __('home.account') }} <a href="{{ route('citizen.sign-in') }}">{{ __('site.sign_in') }}</a></p>
            </div>
            {{-- A picture of the service: a grievance being followed, the receipt code its filer keeps. Sample values only; hidden from screen readers. --}}
            <div class="hero-art" aria-hidden="true">
                <div class="hero-phone">
                    <div class="phone-screen">
                        <p class="phone-top"><span>{{ __('track.eyebrow') }}</span> <b>{{ __('track.reference', ['reference' => 'GMS-2019-000123']) }}</b></p>
                        <div class="phone-body">
                            <p class="phone-card"><span class="hero-chip">{{ __('track.stage.being_looked_into') }}</span> {{ __('track.stage.being_looked_into_text') }}</p>
                            <ol class="phone-stages">
                                <li class="done">{{ __('track.stage.received') }}</li>
                                <li class="done">{{ __('track.stage.initial_review') }}</li>
                                <li class="now">{{ __('track.stage.being_looked_into') }}</li>
                                <li>{{ __('track.stage.decision_made') }}</li>
                                <li>{{ __('track.stage.closed') }}</li>
                            </ol>
                        </div>
                    </div>
                </div>
                <p class="hero-float hero-float-code"><span>{{ __('filing.receipt.code') }}</span> <b>{{ __('home.sample_code') }}</b></p>
                <p class="hero-float hero-float-anon"><x-citizen.icon name="eye-off" /> {{ __('home.trust.anonymous') }}</p>
            </div>
            <p class="hero-credit">{{ __('home.hero_credit', ['credit' => \App\Support\Photos::credit('wall')]) }} · <a href="{{ route('citizen.credits') }}">{{ __('credits.title') }}</a></p>
        </div>
    </section>
    <div class="wrap">
        <ul class="trust-card">
            <li><span class="tile"><x-citizen.icon name="eye-off" /></span> {{ __('home.trust.anonymous') }}</li>
            <li><span class="tile tile-gold"><x-citizen.icon name="pin" /></span> {{ __('home.trust.ethiopia') }}</li>
            <li><span class="tile tile-coral"><x-citizen.icon name="rights" /></span> {{ __('home.trust.no_trackers') }}</li>
        </ul>

        <section class="how" aria-labelledby="how-title">
            <h2 id="how-title">{{ __('home.how') }}</h2>
            <ol class="how-steps">
                @foreach ([1 => 'write', 2 => 'receipt', 3 => 'follow'] as $step => $picture)
                    <li>
                        <div class="how-art"><x-citizen.spot :name="$picture" /><span class="how-number" aria-hidden="true">{{ $step }}</span></div>
                        <h3>{{ __('home.how.'.$step) }}</h3>
                        <p>{{ __('home.how.'.$step.'_text') }}</p>
                    </li>
                @endforeach
            </ol>
            {{-- Every step in full, with pictures of the screens (issue #1249). --}}
            <p class="how-more"><a class="button" data-task="guide" href="{{ route('citizen.guide') }}"><x-citizen.icon name="help" /> {{ __('guide.home_link') }}</a></p>
        </section>

    </div>

    {{-- Harar: what the city is known for, in its own photographs. The figures are UNESCO's, from the World Heritage List entry; the three words are this portal's own, named after what the region's emblem shows, with no claim about the emblem's official meaning (Q02). --}}
    <section class="harar" aria-labelledby="harar-title">
        <div class="wrap">
            <div class="harar-top">
                <div class="harar-photos">
                    <x-citizen.photo class="harar-photo harar-photo-gate" name="gate" :alt="__('photo.gate')" sizes="(max-width: 56rem) 92vw, 27rem" />
                    <x-citizen.photo class="harar-photo harar-photo-house" name="house" :alt="__('photo.house')" sizes="(max-width: 56rem) 46vw, 14rem" />
                    <x-citizen.photo class="harar-photo harar-photo-wall" name="wall-road" :alt="__('photo.wall_road')" sizes="(max-width: 56rem) 46vw, 18rem" />
                </div>
                <div class="harar-words">
                    <p class="harar-eyebrow"><x-citizen.icon name="pin" /> {{ __('harar.eyebrow') }}</p>
                    <h2 id="harar-title">{{ __('harar.title') }}</h2>
                    <p class="harar-text">{{ __('harar.text') }}</p>
                </div>
            </div>
            <ul class="harar-figures">
                @foreach (['gates' => '5', 'mosques' => '82', 'shrines' => '102', 'listed' => '2006'] as $figure => $number)
                    <li data-figure="{{ $figure }}"><b>{{ $number }}</b> <span>{{ __('harar.'.$figure) }}</span></li>
                @endforeach
            </ul>
            <div class="harar-values">
                <p class="harar-values-head"><x-citizen.mark /> <span><b>{{ __('harar.values') }}</b> <span>{{ __('harar.values_text') }}</span></span></p>
                <ul>
                    @foreach (['peace' => 'dove', 'fairness' => 'scale', 'open' => 'gate'] as $value => $icon)
                        <li><span class="tile"><x-citizen.icon :name="$icon" /></span> <b>{{ __('harar.'.$value) }}</b></li>
                    @endforeach
                </ul>
            </div>
            <p class="harar-credit">{{ __('harar.source') }} {{ __('harar.credit', ['credit' => \App\Support\Photos::credit('gate', 'house', 'wall-road')]) }} <a href="{{ route('citizen.credits') }}">{{ __('credits.title') }}</a></p>
        </div>
    </section>

    <div class="wrap">
        <section class="promises-block" aria-labelledby="promises-title">
            <h2 id="promises-title">{{ __('home.promises') }}</h2>
            <ul class="promises">
                @foreach (['anonymous' => 'eye-off', 'blocked' => 'lock', 'on_time' => 'clock', 'appeal' => 'again'] as $promise => $icon)
                    <li data-promise="{{ $promise }}"><span class="tile"><x-citizen.icon :name="$icon" /></span><div><b>{{ __('home.promise.'.$promise) }}</b> <span>{{ __('home.promise.'.$promise.'_text') }}</span></div></li>
                @endforeach
            </ul>
        </section>

        <section class="rights-banner" aria-labelledby="rights-title">
            <x-citizen.spot name="rights" />
            <div>
                <h2 id="rights-title">{{ __('home.rights') }}</h2>
                <p>{{ __('home.rights_text') }}</p>
            </div>
            <a class="button" data-task="rights" href="{{ route('citizen.rights') }}">{{ __('home.rights_go') }} <x-citizen.icon name="arrow" /></a>
        </section>
    </div>
</x-citizen.layout>
