{{-- Screen A28b: "You said, we did", what changed because people complained (Q126, Q245). Header band, each story as a card with what people said beside what changed, and the other pages as tiles (design refresh, issue #994). --}}
<x-citizen.layout :title="__('stories.title')">
    <div class="page-head">
        <div class="wrap">
            <p class="eyebrow">{{ __('stats.eyebrow') }}</p>
            <h1>{{ __('stories.title') }}</h1>
            <p class="page-lead">{{ __('stories.lead') }}</p>
            <span class="page-head-art"><x-citizen.spot name="talk" /></span>
        </div>
    </div>
    <div class="wrap page-body">
        @if ($stories === [])
            <p class="notice notice-info" data-stories="none">{{ __('stories.none') }}</p>
        @else
            <ul class="stories">
                @foreach ($stories as $story)
                    <li class="story" data-stories="story">
                        <div class="kind-head">
                            <span class="kind-icon"><x-citizen.icon name="building" /></span>
                            <h2 lang="{{ $story['office_lang'] }}">{{ $story['office'] }}</h2>
                        </div>
                        <dl class="facts">
                            <dt>{{ __('stories.you_said') }}</dt>
                            <dd lang="{{ $story['you_said_lang'] }}">{{ $story['you_said'] }}</dd>
                            <dt>{{ __('stories.we_did') }}</dt>
                            <dd lang="{{ $story['we_did_lang'] }}">{{ $story['we_did'] }}</dd>
                            <dt>{{ __('stories.done') }}</dt>
                            <dd>{{ $story['done'] }}</dd>
                            <dt>{{ __('stories.cases') }}</dt>
                            @if ($story['cases'] === null)
                                <dd data-stories="cases-hidden">{{ __('stories.cases_hidden', ['k' => $k]) }}</dd>
                            @else
                                <dd data-stories="cases">{{ $story['cases'] }}</dd>
                            @endif
                        </dl>
                        <p class="hint">{{ __('stories.published', ['date' => $story['published']]) }}</p>
                    </li>
                @endforeach
            </ul>
        @endif
        <p class="hint">{{ __('stories.notes') }}</p>
        <nav class="hand more-tiles" aria-labelledby="more-heading" data-stories="more">
            <h2 id="more-heading">{{ __('stats.more') }}</h2>
            <ul class="hand-tiles hand-tiles-two">
                @if ($statisticsShown)
                    <li><span class="hand-icon"><x-citizen.icon name="chart" /></span><span><a href="{{ route('citizen.statistics') }}">{{ __('stats.title') }}</a> <span class="hint">{{ __('stats.blurb.statistics') }}</span></span></li>
                @endif
                <li><span class="hand-icon"><x-citizen.icon name="download" /></span><span><a href="{{ route('citizen.open-data') }}">{{ __('open_data.title') }}</a> <span class="hint">{{ __('stats.blurb.open_data') }}</span></span></li>
            </ul>
        </nav>
    </div>
</x-citizen.layout>
