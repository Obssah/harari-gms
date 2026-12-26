<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Every text on the citizen site, the app and the staff console comes from these strings. A translation is a draft until a different language reviewer approves it; a string whose English changed is stale and must be checked again. A language is ready for citizens when every citizen string is approved.') }}
    </p>

    @php($coverage = $this->coverage())
    {{-- The prototype's D14 tiles (issue #1227). --}}
    <ul class="console-stats console-admin-tiles">
        @foreach (\App\Filament\Admin\Pages\TranslationsPage::tiles($coverage) as $tile)
            <li class="console-stat">
                <span class="console-stat-label">{{ $tile['language'] }}</span>
                <span class="console-stat-count">{{ $tile['percent'] }}%</span>
                <meter class="console-home-meter" min="0" max="100" low="50" high="90" optimum="100" value="{{ $tile['percent'] }}">{{ $tile['percent'] }}%</meter>
                <span class="console-admin-tile-note">{{ __(':approved of :keys keys approved', ['approved' => $tile['approved'], 'keys' => $tile['keys']]) }}</span>
                <span class="console-admin-tile-note">{{ $tile['ready'] ? __('Ready for citizens') : __('Not ready for citizens') }}</span>
            </li>
        @endforeach
    </ul>

    <x-filament::section :heading="__('Coverage')">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-start">
                    <th class="text-start">{{ __('Language') }}</th>
                    <th class="text-start">{{ __('Approved') }}</th>
                    <th class="text-start">{{ __('Draft') }}</th>
                    <th class="text-start">{{ __('Stale') }}</th>
                    <th class="text-start">{{ __('Missing') }}</th>
                    <th class="text-start">{{ __('Citizen strings approved') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($coverage as $row)
                    <tr>
                        <td>{{ $row['locale'] }}</td>
                        <td>{{ __(':count of :total', ['count' => $row['approved'], 'total' => $row['keys']]) }}</td>
                        <td>{{ $row['draft'] }}</td>
                        <td>{{ $row['stale'] }}</td>
                        <td>{{ $row['missing'] }}</td>
                        <td>
                            {{ __(':count of :total', ['count' => $row['citizen_approved'], 'total' => $row['citizen_keys']]) }}
                            · {{ $row['citizen_ready'] ? __('Ready for citizens') : __('Not ready for citizens') }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
