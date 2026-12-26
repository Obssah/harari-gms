<x-filament-panels::page>
    <p class="text-sm">
        {{ __('What became of the AI suggestions, per capability and language. The acceptance rate is the accepted suggestions over those accepted or rejected; a suggestion nobody answered on a closed or 14-day-old case counts as ignored. No case appears here. Machine Harari is never suggested, so Harari has no translation or transcription row.') }}
    </p>

    @php($overview = \App\Filament\Admin\Pages\AiGovernancePage::overview($this->rows()))
    {{-- The prototype's D15 (issue #1227): acceptance per capability, and by language. --}}
    @if ($overview['capabilities'] === [])
        <p class="text-sm">{{ __('No suggestion was made in the period.') }}</p>
    @else
        <ul class="console-stats console-admin-tiles">
            @foreach ($overview['capabilities'] as $tile)
                <li class="console-stat">
                    <span class="console-stat-label font-mono">{{ $tile['capability'] }}</span>
                    <span class="console-stat-count">{{ $tile['percent'] === null ? '—' : $tile['percent'].'%' }}</span>
                    <span class="console-admin-tile-note">{{ __(':decided decided of :suggestions suggestions', ['decided' => $tile['decided'], 'suggestions' => $tile['suggestions']]) }}</span>
                </li>
            @endforeach
        </ul>

        <x-filament::section :heading="__('Acceptance by language')" :description="__('Accepted over decided, every capability together: the bias check. Below 70% is marked low.')">
            <ul class="console-home-bars">
                @foreach ($overview['languages'] as $bar)
                    <li>
                        <span class="console-home-bar-label">{{ $bar['language'] }}</span>
                        @if ($bar['percent'] === null)
                            <span class="console-home-bar-value">{{ __('Nothing decided yet') }}</span>
                            <span></span>
                        @else
                            <meter class="console-home-meter" min="0" max="100" low="70" high="85" optimum="100" value="{{ $bar['percent'] }}">{{ $bar['percent'] }}%</meter>
                            <span class="console-home-bar-value">{{ $bar['percent'] }}%@if ($bar['low']) · {{ __('low') }}@endif</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
