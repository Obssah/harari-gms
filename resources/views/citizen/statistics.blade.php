{{-- Screen A28: the public statistics, counts and shares with small numbers hidden (Q125, Q244). --}}
<x-citizen.layout :title="__('stats.title')">
    <div class="wrap">
        <h1>{{ __('stats.title') }}</h1>
        <p>{{ __('stats.lead') }}</p>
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
        @if ($invalid)
            <p class="notice notice-warn" role="alert" data-stats="invalid">{{ __('api.statistics.invalid') }}</p>
        @elseif ($rows === [])
            <p class="notice notice-info" data-stats="none">{{ __('stats.none') }}</p>
        @else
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
        <nav class="page-list" aria-labelledby="more-heading" data-stats="more">
            <h2 id="more-heading">{{ __('stats.more') }}</h2>
            <ul>
                <li><a href="{{ route('citizen.stories') }}">{{ __('stories.title') }}</a></li>
                <li><a href="{{ route('citizen.open-data') }}">{{ __('open_data.title') }}</a></li>
            </ul>
        </nav>
    </div>
</x-citizen.layout>
