<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Cases by the month they were filed, Addis Ababa time. A count under 5 is hidden, and sometimes one more so that a hidden count cannot be worked out from the others. A rate over fewer than 5 cases is not shown. No case or person can be seen here.') }}
    </p>
    @php($overview = $this->overview())
    @if ($overview !== null)
        <div class="console-exec">
            <div class="console-exec-head">
                <div class="console-exec-periods" role="group" aria-label="{{ __('Period') }}">
                    @foreach (\App\Filament\Pages\ExecutiveDashboardPage::periods() as $key => $label)
                        <x-filament::button
                            size="sm"
                            :color="$this->period === $key ? 'primary' : 'gray'"
                            :outlined="$this->period !== $key"
                            aria-pressed="{{ $this->period === $key ? 'true' : 'false' }}"
                            wire:click="choosePeriod('{{ $key }}')"
                        >
                            {{ $label }}
                        </x-filament::button>
                    @endforeach
                </div>
                <p class="console-exec-months">{{ __(':months, against :before', ['months' => $overview['months'], 'before' => $overview['before']]) }}</p>
            </div>

            <ul class="console-stats console-exec-tiles">
                @foreach ($overview['tiles'] as $tile)
                    <li class="console-stat">
                        <span class="console-stat-label">{{ $tile['label'] }}</span>
                        <span class="console-stat-count">{{ $tile['value'] }}</span>
                        @if ($tile['change'] !== null)
                            <span class="console-exec-change console-exec-{{ $tile['tone'] }}">{{ $tile['change'] }}</span>
                        @endif
                        @if ($tile['note'] !== null)
                            <span class="console-exec-note">{{ $tile['note'] }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>

            <div class="console-exec-grid">
                <x-filament::section :heading="__('Monthly volume')" :description="__('Cases filed each month, the last 12 months; the months of the period in bold.')">
                    <ul class="console-home-bars console-exec-bars">
                        @foreach ($overview['volume'] as $bar)
                            <li @class(['console-exec-in-period' => $bar['in_period']])>
                                <span class="console-home-bar-label">{{ $bar['month'] }}</span>
                                <meter class="console-home-meter" min="0" max="100" value="{{ $bar['share'] }}">{{ $bar['share'] }}%</meter>
                                <span class="console-home-bar-value">{{ $bar['filed'] ?? __('Hidden') }}</span>
                            </li>
                        @endforeach
                    </ul>
                </x-filament::section>

                <x-filament::section :heading="__('On time by office')" :description="__('The share of resolutions on time in the period, lowest first.')">
                    @if ($overview['on_time'] === [])
                        <p class="text-sm">{{ __('No office has enough closed cases in the period to show a rate.') }}</p>
                    @else
                        <ul class="console-home-bars console-exec-bars">
                            @foreach ($overview['on_time'] as $bar)
                                <li>
                                    <span class="console-home-bar-label">{{ $bar['office'] }}</span>
                                    <meter class="console-home-meter" min="0" max="100" low="70" high="85" optimum="100" value="{{ $bar['percent'] }}">{{ $bar['percent'] }}%</meter>
                                    <span class="console-home-bar-value">{{ $bar['percent'] }}%</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($overview['on_time_hidden'] > 0)
                        <p class="console-exec-note">{{ trans_choice('One office has too few cases to show a rate.|:count offices have too few cases to show a rate.', $overview['on_time_hidden']) }}</p>
                    @endif
                </x-filament::section>

                <x-filament::section :heading="__('Cases per woreda')" :description="__('Cases filed in the period in each woreda, as counts; a count under 5 is hidden.')">
                    @if ($overview['woredas'] === [])
                        <p class="text-sm">{{ __('No woreda is in the directory yet.') }}</p>
                    @else
                        <ul class="console-home-bars console-exec-bars">
                            @foreach ($overview['woredas'] as $bar)
                                <li>
                                    <span class="console-home-bar-label">{{ $bar['woreda'] }}</span>
                                    <meter class="console-home-meter" min="0" max="100" value="{{ $bar['share'] }}">{{ $bar['share'] }}%</meter>
                                    <span class="console-home-bar-value">{{ $bar['filed'] ?? __('Hidden') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-filament::section>

                <x-filament::section :heading="__('Repeat-issue offices')" :description="__('Offices with at least 5 cases filed in the period whose current root cause is the same.')">
                    @if ($overview['repeat'] === [])
                        <p class="text-sm">{{ __('No office has 5 or more cases of one root cause in the period.') }}</p>
                    @else
                        <table class="w-full text-sm">
                            <thead>
                                <tr>
                                    <th class="text-start" scope="col">{{ __('Office') }}</th>
                                    <th class="text-start" scope="col">{{ __('Repeat cause') }}</th>
                                    <th class="text-end" scope="col">{{ __('Cases') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($overview['repeat'] as $row)
                                    <tr>
                                        <td>{{ $row['office'] }}</td>
                                        <td>{{ $row['cause'] }}</td>
                                        <td class="text-end">{{ $row['cases'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </x-filament::section>
            </div>
        </div>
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
