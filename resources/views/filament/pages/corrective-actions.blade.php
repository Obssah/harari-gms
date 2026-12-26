<x-filament-panels::page>
    <p class="text-sm">
        {{ __('What the offices you cover must put right for a root cause found in cases, tracked until it is done or dropped. Open actions come first, soonest due; dates are in Addis Ababa.') }}
    </p>

    @php($rollUp = $this->rollUp())
    <x-filament::section :heading="__('By root cause')" :description="__('Each root cause with the cases whose current root cause it is, among the cases you may see, their lead offices, and the corrective action for it: an open one first.')">
        @if ($rollUp === [])
            <p class="text-sm">{{ __('No case you may see has a root cause yet, and no action is open for one.') }}</p>
        @else
            <table class="w-full text-sm console-root-causes">
                <thead>
                    <tr>
                        <th class="text-start" scope="col">{{ __('Root cause') }}</th>
                        <th class="text-end" scope="col">{{ __('Cases') }}</th>
                        <th class="text-start" scope="col">{{ __('Offices') }}</th>
                        <th class="text-start" scope="col">{{ __('Corrective action') }}</th>
                        <th class="text-start" scope="col">{{ __('Owner') }}</th>
                        <th class="text-start" scope="col">{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rollUp as $row)
                        <tr>
                            <td>{{ $row['label'] }}</td>
                            <td class="text-end console-root-causes-count">{{ $row['cases'] }}</td>
                            <td>{{ $row['offices'] === '' ? '—' : $row['offices'] }}</td>
                            <td>
                                @if ($row['action'] === null)
                                    <span class="console-root-causes-none">{{ __('No action yet') }}</span>
                                @else
                                    {{ $row['action'] }}
                                    @if ($row['more'] > 0)
                                        <span class="console-root-causes-more">{{ trans_choice('and one more|and :count more', $row['more']) }}</span>
                                    @endif
                                @endif
                            </td>
                            <td>{{ $row['owner'] ?? '—' }}</td>
                            <td>
                                @if ($row['status'] !== null)
                                    <x-filament::badge :color="$row['color']">{{ $row['status'] }}</x-filament::badge>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
