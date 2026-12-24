{{-- Screen A01 (Home): file and track from the hero, what the site promises, and the way to the rights pages. The warm app look chosen from the mockups (ADR-0044; issue #1100). --}}
<x-citizen.layout :hero="true">
    <section class="hero">
        <div class="wrap hero-grid">
            <div class="hero-text">
                <p class="eyebrow">{{ __('home.eyebrow') }}</p>
                <h1>{{ __('home.title') }}</h1>
                <p class="hero-lead">{{ __('home.lead') }}</p>
                <p class="hero-actions">
                    <a class="button button-cta" data-task="file" href="{{ route('citizen.file') }}">{{ __('home.file') }} <x-citizen.icon name="arrow" /></a>
                    <a class="button button-ghost" data-task="track" href="{{ route('citizen.track') }}"><x-citizen.icon name="track" /> {{ __('home.track') }}</a>
                </p>
            </div>
            {{-- A picture of the service: the gate, a person writing, the receipt code they keep and a grievance being followed. Sample values only; hidden from screen readers. --}}
            <div class="hero-art" aria-hidden="true">
                <x-citizen.scene class="hero-scene" />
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
                <p class="hero-float hero-float-status"><span class="hero-ref">{{ __('track.reference', ['reference' => 'GMS-2019-000123']) }}</span> <span class="hero-chip">{{ __('track.stage.being_looked_into') }}</span> <span class="hero-bars"><i class="done"></i><i class="done"></i><i class="now"></i><i></i><i></i></span></p>
                <p class="hero-float hero-float-anon"><x-citizen.icon name="eye-off" /> {{ __('home.trust.anonymous') }}</p>
            </div>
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
        </section>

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
