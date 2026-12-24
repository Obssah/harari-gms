{{-- Screen A28: the public statistics, counts and shares with small numbers hidden (Q125, Q244). Header band, the choices in a raised card, last month at a glance and the table in a card (design refresh, issue #994). --}}
<x-citizen.layout :title="__('stats.title')">
    <div class="page-head page-head-wide">
        <div class="wrap">
            <p class="eyebrow">{{ __('stats.eyebrow') }}</p>
            <h1>{{ __('stats.title') }}</h1>
            <p class="page-lead">{{ __('stats.lead') }}</p>
            <span class="page-head-art"><x-citizen.spot name="chart" /></span>
        </div>
    </div>
    <div class="wrap page-body page-body-wide">
        <div class="finder">
            <nav class="kinds" aria-label="{{ __('stats.by') }}">
                <ul>
                    @foreach ($groupings as $grouping)
                        <li><a href="{{ route('citizen.statistics', $grouping === 'region' ? [] : ['by' => $grouping]) }}" aria-current="{{ $by === $grouping ? 'true' : 'false' }}">{{ __('stats.by.'.$grouping) }}</a></li>
                    @endforeach
                </ul>
            </nav>
            @if ($by !== 'region')
                <form class="search" method="get" action="{{ route('citizen.statistics') }}" data-stats="month">
                    <input type="hidden" name="by" value="{{ $by }}">
                    <label for="month">{{ __('stats.month_pick') }}</label>
                    <div class="search-row">
                        <select id="month" name="month">
                            @foreach ($months as $option)
                                <option value="{{ $option['value'] }}"{{ $option['value'] === $month ? ' selected' : '' }}>{{ $option['label'] }}</option>
                            @endforeach
                        </select>
                        <button class="button" type="submit">{{ __('stats.show') }}</button>
                    </div>
                </form>
            @endif
        </div>
        @if ($invalid)
            <p class="notice notice-warn" role="alert" data-stats="invalid">{{ __('api.statistics.invalid') }}</p>
        @elseif ($rows === [])
            <p class="notice notice-info" data-stats="none">{{ __('stats.none') }}</p>
        @else
            @if ($by === 'region')
                <section class="glance" aria-labelledby="glance-title" data-stats="glance">
                    <h2 id="glance-title">{{ __('stats.glance', ['month' => $rows[0]['label']]) }}</h2>
                    <dl class="glance-tiles">
                        @foreach (['filed', 'closed', 'median_days', 'rating'] as $column)
                            <div class="glance-tile" data-glance="{{ $column }}">
                                <dt>{{ __('stats.col.'.$column) }}</dt>
                                @if ($rows[0]['cells'][$column] === null)
                                    <dd><span class="glance-dash" aria-hidden="true">–</span><span class="visually-hidden">{{ __('stats.hidden_cell') }}</span></dd>
                                @else
                                    <dd>{{ $rows[0]['cells'][$column] }}</dd>
                                @endif
                            </div>
                        @endforeach
                    </dl>
                </section>
            @endif
            <div class="table-wrap" role="region" aria-labelledby="stats-caption" tabindex="0">
                <table class="stats" data-stats="table">
                    <caption id="stats-caption">{{ $by === 'region' ? __('stats.caption.region') : __('stats.caption.'.$by, ['month' => $monthLabel]) }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ $by === 'region' ? __('stats.col.month') : __('stats.by.'.$by) }}</th>
                            @foreach (['filed', 'closed', 'on_time', 'median_days', 'appealed', 'rating'] as $column)
                                <th scope="col">{{ __('stats.col.'.$column) }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <th scope="row" lang="{{ $row['lang'] }}">{{ $row['label'] }}</th>
                                @foreach ($row['cells'] as $column => $value)
                                    @if ($value === null)
                                        <td data-col="{{ $column }}" class="stats-hidden"><span aria-hidden="true">–</span><span class="visually-hidden">{{ __('stats.hidden_cell') }}</span></td>
                                    @else
                                        <td data-col="{{ $column }}">{{ $value }}</td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="hint" data-stats="hidden">{{ __('stats.hidden', ['k' => $k]) }}</p>
        @endif
        @if ($built !== null)
            <p class="hint" data-stats="built">{{ __('stats.built', ['date' => $built]) }}</p>
        @endif
        <p class="hint">{{ __('stats.notes') }}</p>
        <nav class="hand more-tiles" aria-labelledby="more-heading" data-stats="more">
            <h2 id="more-heading">{{ __('stats.more') }}</h2>
            <ul class="hand-tiles hand-tiles-two">
                <li><span class="hand-icon"><x-citizen.icon name="chat" /></span><span><a href="{{ route('citizen.stories') }}">{{ __('stories.title') }}</a> <span class="hint">{{ __('stats.blurb.stories') }}</span></span></li>
                <li><span class="hand-icon"><x-citizen.icon name="download" /></span><span><a href="{{ route('citizen.open-data') }}">{{ __('open_data.title') }}</a> <span class="hint">{{ __('stats.blurb.open_data') }}</span></span></li>
            </ul>
        </nav>
    </div>
</x-citizen.layout>
