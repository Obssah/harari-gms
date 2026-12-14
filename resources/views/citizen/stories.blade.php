{{-- Screen A28b: "You said, we did", what changed because people complained (Q126, Q245). --}}
<x-citizen.layout :title="__('stories.title')">
    <div class="wrap">
        <h1>{{ __('stories.title') }}</h1>
        <p>{{ __('stories.lead') }}</p>
        @if ($stories === [])
            <p class="notice notice-info" data-stories="none">{{ __('stories.none') }}</p>
        @else
            <ul class="stories">
                @foreach ($stories as $story)
                    <li class="story" data-stories="story">
                        <h2 lang="{{ $story['office_lang'] }}">{{ $story['office'] }}</h2>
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
        <nav class="page-list" aria-labelledby="more-heading" data-stories="more">
            <h2 id="more-heading">{{ __('stats.more') }}</h2>
            <ul>
                @if ($statisticsShown)
                    <li><a href="{{ route('citizen.statistics') }}">{{ __('stats.title') }}</a></li>
                @endif
                <li><a href="{{ route('citizen.open-data') }}">{{ __('open_data.title') }}</a></li>
            </ul>
        </nav>
    </div>
</x-citizen.layout>
