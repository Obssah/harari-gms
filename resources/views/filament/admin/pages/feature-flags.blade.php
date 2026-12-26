@php($summary = $this->summary())
<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Every flag is off at launch. A locked flag sends data abroad; only a reviewed migration turns it on.') }}
    </p>

    <p class="text-sm console-admin-summary">
        {{ __(':on of :all flags on', ['on' => $summary['flags_on'], 'all' => $summary['flags']]) }}
        · {{ __(':on of :all AI switches on', ['on' => $summary['switches_on'], 'all' => $summary['switches']]) }}
    </p>

    {{ $this->table }}

    {{-- The AI kill switches on the same screen, as the prototype's D13 (issue #1227); their actions stay on AI switches. --}}
    <x-filament::section :heading="__('AI switches')" :description="__('Each AI capability and the languages it is on in. Turn one on or off, or use the kill switch, on AI switches.')">
        <x-slot name="afterHeader">
            <x-filament::link :href="\App\Filament\Admin\Pages\AiSwitchesPage::getUrl()" icon="heroicon-m-arrow-right" icon-position="after">{{ __('Open AI switches') }}</x-filament::link>
        </x-slot>
        <ul class="console-admin-switches">
            @foreach ($summary['capabilities'] as $capability)
                <li>
                    <span class="font-mono">{{ $capability['capability'] }}</span>
                    @if ($capability['on'] === [])
                        <x-filament::badge color="gray">{{ __('Off in every language') }}</x-filament::badge>
                    @else
                        <x-filament::badge color="success">{{ __('On in :languages', ['languages' => implode(', ', $capability['on'])]) }}</x-filament::badge>
                    @endif
                </li>
            @endforeach
        </ul>
    </x-filament::section>
</x-filament-panels::page>
