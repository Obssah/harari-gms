<x-filament-panels::page>
    <p class="text-sm">
        {{ __('The offices and units that cases are routed to. Write names in English; their translations are approved in the translation editor. An office or unit that is no longer used is made not active, never deleted.') }}
    </p>

    @php($regionTree = $this->regionTree())
    @if ($regionTree !== [])
        <x-filament::section :heading="__('Region')" :description="__('Every office and its units. Choose one to open it in the table below. An official linked to a staff account is kept from the open cases that name them.')" collapsible>
            <ul class="console-org-tree">
                @foreach ($regionTree as $office)
                    <li>
                        <button type="button" class="console-org-node @if ($office['open']) is-open @endif" wire:click="openOffice('{{ $office['id'] }}')" @if ($office['open']) aria-current="true" @endif>
                            <span class="console-org-name">{{ $office['label'] }}</span>
                            <x-filament::badge color="gray">{{ $office['place'] }}</x-filament::badge>
                            @unless ($office['active'])
                                <x-filament::badge color="warning">{{ __('not active') }}</x-filament::badge>
                            @endunless
                        </button>
                        @if ($office['units'] !== [])
                            <ul>
                                @foreach ($office['units'] as $unit)
                                    <li>
                                        <button type="button" class="console-org-node @if ($unit['open']) is-open @endif" wire:click="openTreeUnit('{{ $office['id'] }}', '{{ $unit['id'] }}')" @if ($unit['open']) aria-current="true" @endif>
                                            <span class="console-org-name">{{ $unit['label'] }}</span>
                                            <x-filament::badge color="gray">{{ trans_choice(':count position|:count positions', $unit['positions']) }}</x-filament::badge>
                                            @if ($unit['officials'] > 0)
                                                <x-filament::badge color="gray">{{ trans_choice(':count official|:count officials', $unit['officials']) }}</x-filament::badge>
                                            @endif
                                            @if ($unit['linked'] > 0)
                                                <x-filament::badge color="info">{{ __(':count linked', ['count' => $unit['linked']]) }}</x-filament::badge>
                                            @endif
                                            @if ($unit['shown'] > 0)
                                                <x-filament::badge color="success">{{ __(':count listed for filers', ['count' => $unit['shown']]) }}</x-filament::badge>
                                            @endif
                                            @unless ($unit['active'])
                                                <x-filament::badge color="warning">{{ __('not active') }}</x-filament::badge>
                                            @endunless
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
