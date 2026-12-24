{{-- Screen A28c: the monthly open-data files, frozen once released (Q127, Q245). Header band, each month as a card with its downloads, the columns as a card and the other pages as tiles (design refresh, issue #994). --}}
<x-citizen.layout :title="__('open_data.title')">
    <div class="page-head">
        <div class="wrap">
            <p class="eyebrow">{{ __('stats.eyebrow') }}</p>
            <h1>{{ __('open_data.title') }}</h1>
            <p class="page-lead">{{ __('open_data.lead') }}</p>
            <span class="page-head-art"><x-citizen.spot name="data" /></span>
        </div>
    </div>
    <div class="wrap page-body">
        @if ($releases === [])
            <p class="notice notice-info" data-open-data="none">{{ __('open_data.none') }}</p>
        @else
            <ul class="releases">
                @foreach ($releases as $release)
                    <li class="release" data-open-data="{{ $release['month'] }}">
                        <div class="kind-head">
                            <span class="kind-icon"><x-citizen.icon name="download" /></span>
                            <div>
                                <h2>{{ $release['label'] }}</h2>
                                <p class="hint">{{ __('open_data.released', ['date' => $release['released']]) }}</p>
                            </div>
                        </div>
                        <p class="release-files">
                            <a class="button" href="{{ $release['csv'] }}" download>{{ __('open_data.csv', ['month' => $release['label']]) }}</a>
                            <a href="{{ $release['json'] }}">{{ __('open_data.json', ['month' => $release['label']]) }}</a>
                        </p>
                    </li>
                @endforeach
            </ul>
        @endif
        <section class="columns-card" aria-labelledby="columns-heading">
            <h2 id="columns-heading">{{ __('open_data.columns') }}</h2>
            <dl class="facts" data-open-data="columns">
                @foreach ($columns as $column)
                    <dt><code>{{ $column }}</code></dt>
                    <dd>{{ __('open_data.column.'.$column, ['k' => $k]) }}</dd>
                @endforeach
            </dl>
        </section>
        <p class="hint">{{ __('open_data.notes', ['k' => $k]) }}</p>
        <nav class="hand more-tiles" aria-labelledby="more-heading" data-open-data="more">
            <h2 id="more-heading">{{ __('stats.more') }}</h2>
            <ul class="hand-tiles hand-tiles-two">
                @if ($statisticsShown)
                    <li><span class="hand-icon"><x-citizen.icon name="chart" /></span><span><a href="{{ route('citizen.statistics') }}">{{ __('stats.title') }}</a> <span class="hint">{{ __('stats.blurb.statistics') }}</span></span></li>
                @endif
                <li><span class="hand-icon"><x-citizen.icon name="chat" /></span><span><a href="{{ route('citizen.stories') }}">{{ __('stories.title') }}</a> <span class="hint">{{ __('stats.blurb.stories') }}</span></span></li>
            </ul>
        </nav>
    </div>
</x-citizen.layout>
