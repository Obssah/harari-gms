{{-- Screen A01 (Home): the three tasks File · Track · Rights, and what the site promises. A task links only once its screens are built (Q237). Design refresh: issue #986. --}}
<x-citizen.layout :hero="true">
    <section class="hero">
        <div class="wrap hero-grid">
            <div class="hero-text">
                <p class="eyebrow">{{ __('home.eyebrow') }}</p>
                <h1>{{ __('home.title') }}</h1>
                <p class="hero-lead">{{ __('home.lead') }}</p>
                @if (Route::has('citizen.file') || Route::has('citizen.track'))
                    <p class="hero-actions">
                        @if (Route::has('citizen.file'))
                            <a class="button button-cta" href="{{ route('citizen.file') }}">{{ __('home.file') }} <x-citizen.icon name="arrow" /></a>
                        @endif
                        @if (Route::has('citizen.track'))
                            <a class="button button-ghost" href="{{ route('citizen.track') }}">{{ __('home.track') }}</a>
                        @endif
                    </p>
                @endif
                <ul class="trust">
                    <li><x-citizen.icon name="eye-off" /> {{ __('home.trust.no_trackers') }}</li>
                    <li><x-citizen.icon name="pin" /> {{ __('home.trust.ethiopia') }}</li>
                    <li><x-citizen.icon name="mask" /> {{ __('home.trust.anonymous') }}</li>
                </ul>
            </div>
            <div class="hero-art" aria-hidden="true">
                <div class="hero-card">
                    <span class="hero-card-label">{{ __('home.how.2') }}</span>
                    <span class="hero-card-code">{{ __('home.sample_code') }}</span>
                    <span class="hero-card-steps"><i class="done"></i><i class="done"></i><i class="now"></i><i></i></span>
                </div>
            </div>
        </div>
    </section>
    <div class="wrap">
        <ul class="tasks">
            @foreach ([['file', 'citizen.file'], ['track', 'citizen.track'], ['rights', 'citizen.rights']] as [$task, $route])
                <li class="task" data-task="{{ $task }}">
                    <span class="task-icon"><x-citizen.icon :name="$task" /></span>
                    <h2>
                        @if (Route::has($route))
                            <a href="{{ route($route) }}">{{ __('home.'.$task) }}</a>
                        @else
                            {{ __('home.'.$task) }}
                        @endif
                    </h2>
                    <p>{{ __('home.'.$task.'_text') }}</p>
                    @if (Route::has($route))
                        <span class="task-go"><x-citizen.icon name="arrow" /></span>
                    @else
                        <p class="task-soon">{{ __('home.soon') }}</p>
                    @endif
                </li>
            @endforeach
        </ul>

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
                    <li><span class="promise-tick"><x-citizen.icon name="check" /></span><b>{{ __('home.promise.'.$promise) }}</b> <span>{{ __('home.promise.'.$promise.'_text') }}</span></li>
                @endforeach
            </ul>
        </section>
    </div>
</x-citizen.layout>
