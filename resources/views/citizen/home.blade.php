{{-- Screen A01 (Home): the three tasks File · Track · Rights, and what the site promises. A task links only once its screens are built (Q237). --}}
<x-citizen.layout :hero="true" :offline="true">
    <section class="hero">
        <div class="wrap">
            <h1>{{ __('home.title') }}</h1>
            <p>{{ __('home.lead') }}</p>
        </div>
    </section>
    <div class="wrap">
        <ul class="tasks">
            @foreach ([['file', 'citizen.file'], ['track', 'citizen.track'], ['rights', 'citizen.rights']] as [$task, $route])
                <li class="task" data-task="{{ $task }}">
                    <h2>
                        @if (Route::has($route))
                            <a href="{{ route($route) }}">{{ __('home.'.$task) }}</a>
                        @else
                            {{ __('home.'.$task) }}
                        @endif
                    </h2>
                    <p>{{ __('home.'.$task.'_text') }}</p>
                    @unless (Route::has($route))
                        <p class="task-soon">{{ __('home.soon') }}</p>
                    @endunless
                </li>
            @endforeach
        </ul>
        <h2>{{ __('home.promises') }}</h2>
        <ul class="promises">
            @foreach (['anonymous', 'blocked', 'on_time', 'appeal'] as $promise)
                <li><b>{{ __('home.promise.'.$promise) }}</b> <span>{{ __('home.promise.'.$promise.'_text') }}</span></li>
            @endforeach
        </ul>
    </div>
</x-citizen.layout>
