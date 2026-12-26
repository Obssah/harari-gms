@php($status = $this->status())
<x-filament-panels::page>
    {{-- The prototype's D17 tiles (issue #1225). --}}
    <ul class="console-stats console-admin-tiles">
        @foreach (\App\Filament\Admin\Pages\AuditIntegrity::tiles($status) as $tile)
            <li class="console-stat">
                <span class="console-stat-label">{{ $tile['label'] }}</span>
                <span @class(['console-admin-tile-value', 'console-admin-tile-'.$tile['tone']])>{{ $tile['value'] }}</span>
                <span class="console-admin-tile-note">{{ $tile['note'] }}</span>
            </li>
        @endforeach
    </ul>

    <x-filament::section :heading="__('The chain')">
        <dl class="grid gap-2 text-sm sm:grid-cols-2">
            <dt class="font-medium">{{ __('Last event') }}</dt>
            <dd>{{ $status['last_event_id'] }}</dd>
            <dt class="font-medium">{{ __('Partitions ready through') }}</dt>
            <dd>{{ $status['partitioned_through'] }}</dd>
        </dl>
    </x-filament::section>

    <x-filament::section :heading="__('Last check')">
        @if ($status['last_check'] === null)
            <p class="text-sm">{{ __('The chain has not been checked yet.') }}</p>
        @else
            <dl class="grid gap-2 text-sm sm:grid-cols-2">
                <dt class="font-medium">{{ __('Result') }}</dt>
                <dd>
                    @if ($status['last_check']['sound'])
                        <x-filament::badge color="success">{{ __('Sound') }}</x-filament::badge>
                    @else
                        <x-filament::badge color="danger">{{ __('Problem found') }}</x-filament::badge>
                    @endif
                </dd>
                <dt class="font-medium">{{ __('Checked at') }}</dt>
                <dd>{{ $status['last_check']['checked_at'] }}</dd>
                <dt class="font-medium">{{ __('Checked by') }}</dt>
                <dd>{{ $status['last_check']['checked_by'] ?? __('The nightly check') }}</dd>
                <dt class="font-medium">{{ __('Up to event') }}</dt>
                <dd>{{ $status['last_check']['up_to_event_id'] }}</dd>
                @if ($status['last_check']['problem'] !== null)
                    <dt class="font-medium">{{ __('Problem') }}</dt>
                    <dd>{{ $status['last_check']['problem'] }} ({{ __('first bad event: :id', ['id' => $status['last_check']['first_bad_id'] ?? '—']) }})</dd>
                @endif
                @foreach ($status['last_check']['anchor_problems'] as $problem)
                    <dt class="font-medium">{{ __('Anchor problem') }}</dt>
                    <dd>{{ $problem }}</dd>
                @endforeach
            </dl>
        @endif
    </x-filament::section>

    <x-filament::section :heading="__('Last anchor')">
        @if ($status['last_anchor'] === null)
            <p class="text-sm">{{ __('No anchor has been made yet.') }}</p>
        @else
            <dl class="grid gap-2 text-sm sm:grid-cols-2">
                <dt class="font-medium">{{ __('Anchored at') }}</dt>
                <dd>{{ $status['last_anchor']['anchored_at'] }}</dd>
                <dt class="font-medium">{{ __('Up to event') }}</dt>
                <dd>{{ $status['last_anchor']['up_to_event_id'] }}</dd>
            </dl>
        @endif
        <p class="mt-2 text-sm">{{ __('Events since the last anchor: :count', ['count' => $status['events_since_anchor']]) }}</p>
    </x-filament::section>
</x-filament-panels::page>
