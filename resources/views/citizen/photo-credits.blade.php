{{-- Who took the photographs of Harar on this site, and under which licence (ADR-0045; issue #1131). The licences ask for the author, the licence and the changes to be named; the list is App\Support\Photos, the same one the pictures are served from. The links leave this site, so each says so and sends no referrer. --}}
<x-citizen.layout :title="__('credits.title')">
    <div class="page-head">
        <div class="wrap">
            <p class="eyebrow">{{ __('harar.eyebrow') }}</p>
            <h1>{{ __('credits.title') }}</h1>
            <p class="page-lead">{{ __('credits.lead') }}</p>
        </div>
    </div>
    <div class="wrap page-body">
        <ul class="credits">
            @foreach (\App\Support\Photos::ALL as $name => $photo)
                <li data-photo="{{ $name }}">
                    <x-citizen.photo :name="$name" :alt="__(\App\Support\Photos::key($name))" sizes="(max-width: 48rem) 92vw, 20rem" />
                    <div>
                        <h2>{{ __(\App\Support\Photos::key($name)) }}</h2>
                        <p>{{ __('credits.by', ['author' => $photo['author']]) }}</p>
                        <p>{{ __('credits.licence') }} <a href="{{ $photo['licence_url'] }}" rel="external noopener noreferrer">{{ $photo['licence'] }}</a></p>
                        <p><a href="{{ $photo['source'] }}" rel="external noopener noreferrer">{{ __('credits.source') }}</a></p>
                        <p class="hint">{{ __('credits.changes') }}</p>
                    </div>
                </li>
            @endforeach
        </ul>
        <p class="hint credits-note">{{ __('credits.outside') }}</p>
        <p class="hint credits-note">{{ __('credits.drawings') }}</p>
    </div>
</x-citizen.layout>
