@php($health = $this->health())
@php($tiles = \App\Filament\Admin\Pages\SystemHealth::tiles($health['checks']))
<x-filament-panels::page>
    {{-- The prototype's D18 tiles, for the checks the system has (issue #1225). --}}
    <p class="text-sm">{{ __(':ok of :all checks OK.', ['ok' => $tiles['ok'], 'all' => $tiles['all']]) }}</p>
    <ul class="console-stats console-admin-tiles">
        @foreach ($tiles['tiles'] as $tile)
            <li class="console-stat">
                <span class="console-stat-label">{{ $tile['label'] }}</span>
                <span class="console-admin-tile-value">{{ $tile['summary'] }}</span>
                <span><x-filament::badge :color="$tile['color']">{{ $tile['status'] }}</x-filament::badge></span>
            </li>
        @endforeach
    </ul>

    <x-filament::section :heading="__('Health checks')" :description="$health['checked_at'] === null ? __('No check has run yet. The scheduler runs them every five minutes.') : __('Last run: :at', ['at' => $health['checked_at']])">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-start">
                    <th class="py-1 text-start">{{ __('Check') }}</th>
                    <th class="py-1 text-start">{{ __('Status') }}</th>
                    <th class="py-1 text-start">{{ __('Summary') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($health['checks'] as $check)
                    <tr>
                        <td class="py-1 font-mono">{{ $check['name'] }}</td>
                        <td class="py-1">
                            <x-filament::badge :color="\App\Filament\Admin\Pages\SystemHealth::statusColor($check['status'])">{{ $check['status'] }}</x-filament::badge>
                        </td>
                        <td class="py-1">{{ $check['summary'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section :heading="__('Outbound destinations')" :description="__('Every network destination the configuration points to. An outside destination the egress proxy would refuse is marked not listed.')">
        <table class="w-full text-sm">
            <thead>
                <tr>
                    <th class="py-1 text-start">{{ __('Purpose') }}</th>
                    <th class="py-1 text-start">{{ __('Host') }}</th>
                    <th class="py-1 text-start">{{ __('Port') }}</th>
                    <th class="py-1 text-start">{{ __('Route') }}</th>
                    <th class="py-1 text-start">{{ __('On the proxy allow-list') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($health['outbound'] as $destination)
                    <tr>
                        <td class="py-1 font-mono">{{ $destination['purpose'] }}</td>
                        <td class="py-1 font-mono">{{ $destination['host'] === '' ? '—' : $destination['host'] }}</td>
                        <td class="py-1">{{ $destination['port'] ?? '—' }}</td>
                        <td class="py-1">{{ $destination['route'] }}</td>
                        <td class="py-1">{{ match ($destination['listed']) { true => __('Listed'), false => __('Not listed'), null => '—' } }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-filament::section>
</x-filament-panels::page>
