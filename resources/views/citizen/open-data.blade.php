{{-- Screen A28c: the monthly open-data files, frozen once released (Q127, Q245). --}}
<x-citizen.layout :title="__('open_data.title')">
    <div class="wrap">
        <h1>{{ __('open_data.title') }}</h1>
        <p>{{ __('open_data.lead') }}</p>
        @if ($releases === [])
            <p class="notice notice-info" data-open-data="none">{{ __('open_data.none') }}</p>
        @else
            <ul class="releases">
                @foreach ($releases as $release)
                    <li class="release" data-open-data="{{ $release['month'] }}">
                        <h2>{{ $release['label'] }}</h2>
                        <p class="hint">{{ __('open_data.released', ['date' => $release['released']]) }}</p>
                        <p class="release-files">
                            <a class="button" href="{{ $release['csv'] }}" download>{{ __('open_data.csv', ['month' => $release['label']]) }}</a>
                            <a href="{{ $release['json'] }}">{{ __('open_data.json', ['month' => $release['label']]) }}</a>
                        </p>
                    </li>
                @endforeach
            </ul>
        @endif
        <h2>{{ __('open_data.columns') }}</h2>
        <dl class="facts" data-open-data="columns">
            @foreach ($columns as $column)
                <dt><code>{{ $column }}</code></dt>
                <dd>{{ __('open_data.column.'.$column, ['k' => $k]) }}</dd>
            @endforeach
        </dl>
        <p class="hint">{{ __('open_data.notes', ['k' => $k]) }}</p>
        <nav class="page-list" aria-labelledby="more-heading" data-open-data="more">
            <h2 id="more-heading">{{ __('stats.more') }}</h2>
            <ul>
                @if ($statisticsShown)
                    <li><a href="{{ route('citizen.statistics') }}">{{ __('stats.title') }}</a></li>
                @endif
                <li><a href="{{ route('citizen.stories') }}">{{ __('stories.title') }}</a></li>
            </ul>
        </nav>
    </div>
</x-citizen.layout>
