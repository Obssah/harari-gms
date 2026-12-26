<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Each office over the months chosen, by the month a case was filed, Addis Ababa time. A count under 5 is hidden, and sometimes one more so that a hidden count cannot be worked out from the others. A rate over fewer than 5 cases, or 5 appeals for the appeals upheld, is not shown. Corrective actions are counted as they are: open and overdue now, done or dropped in the period.') }}
    </p>
    @php($cards = $this->cards($this->tableFilters))
    @if ($cards !== [])
        <ul class="console-score-cards">
            @foreach ($cards as $card)
                <li class="console-score-card">
                    <h3 class="console-score-name">{{ $card['name'] }}</h3>
                    <p class="console-score-counts">{{ __('Filed: :filed · still open: :open', ['filed' => $card['filed'], 'open' => $card['still_open']]) }}</p>
                    <ul class="console-home-bars console-score-bars">
                        @foreach ($card['bars'] as $bar)
                            <li>
                                <span class="console-home-bar-label">{{ $bar['label'] }}</span>
                                @if ($bar['meter'] !== null)
                                    <meter class="console-home-meter" min="{{ $bar['meter']['min'] }}" max="{{ $bar['meter']['max'] }}" low="{{ $bar['meter']['low'] }}" high="{{ $bar['meter']['high'] }}" optimum="{{ $bar['meter']['optimum'] }}" value="{{ $bar['meter']['value'] }}">{{ $bar['value'] }}</meter>
                                @else
                                    <span aria-hidden="true"></span>
                                @endif
                                <span class="console-home-bar-value">{{ $bar['value'] }}</span>
                            </li>
                        @endforeach
                        <li>
                            <span class="console-home-bar-label">{{ __('Corrective actions') }}</span>
                            @if ($card['actions_all'] > 0)
                                <meter class="console-home-meter" min="0" max="{{ $card['actions_all'] }}" value="{{ $card['actions_done'] }}">{{ $card['actions'] }}</meter>
                            @else
                                <span aria-hidden="true"></span>
                            @endif
                            <span class="console-home-bar-value">{{ $card['actions'] }}</span>
                        </li>
                    </ul>
                </li>
            @endforeach
        </ul>
    @endif

    {{ $this->table }}

    <p class="text-sm">
        @if ($this->builtAt === null)
            {{ __('The figures have not been built yet. They are rebuilt every night.') }}
        @else
            {{ __('Figures as of :at. They are rebuilt every night.', ['at' => $this->builtAt]) }}
        @endif
    </p>
</x-filament-panels::page>
