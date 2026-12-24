{{-- Screen A01 (Home), redesigned (ADR-0042; audit F1, F2): what the service is, the one main action (file) and the second (track), each offered once; then how it works and the promises. --}}
<x-citizen.layout :hero="true">
    <section class="home-top">
        <div class="wrap">
            <p class="home-label">{{ __('home.eyebrow') }}</p>
            <h1>{{ __('home.title') }}</h1>
            <p class="home-lead">{{ __('home.lead') }}</p>
            <ul class="home-actions">
                <li data-task="file"><a class="button" href="{{ route('citizen.file') }}">{{ __('home.file') }}</a></li>
                <li data-task="track"><a class="button button-secondary" href="{{ route('citizen.track') }}">{{ __('home.track') }}</a></li>
            </ul>
            <ul class="home-trust">
                @foreach (['no_trackers', 'ethiopia', 'anonymous'] as $trust)
                    <li><x-citizen.icon name="check" /> {{ __('home.trust.'.$trust) }}</li>
                @endforeach
            </ul>
        </div>
    </section>
    <div class="wrap">
        <section class="how" aria-labelledby="how-title">
            <h2 id="how-title">{{ __('home.how') }}</h2>
            <ol class="how-steps">
                @foreach ([1, 2, 3] as $step)
                    <li>
                        <span class="how-number" aria-hidden="true">{{ $step }}</span>
                        <h3>{{ __('home.how.'.$step) }}</h3>
                        <p>{{ __('home.how.'.$step.'_text') }}</p>
                    </li>
                @endforeach
            </ol>
        </section>

        <section class="promises-block" aria-labelledby="promises-title">
            <h2 id="promises-title">{{ __('home.promises') }}</h2>
            <ul class="promises">
                @foreach (['anonymous', 'blocked', 'on_time', 'appeal'] as $promise)
                    <li><b>{{ __('home.promise.'.$promise) }}</b> <span>{{ __('home.promise.'.$promise.'_text') }}</span></li>
                @endforeach
            </ul>
            <p class="home-more" data-task="rights"><a href="{{ route('citizen.rights') }}">{{ __('home.rights') }}</a> <span>{{ __('home.rights_text') }}</span></p>
        </section>
    </div>
</x-citizen.layout>
