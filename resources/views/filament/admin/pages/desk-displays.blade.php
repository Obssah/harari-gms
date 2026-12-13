<x-filament-panels::page>
    <p class="text-sm">
        {{ __('A citizen display shows a desk filing\'s receipt to the citizen, and only to them. It keeps its own key; this site never sees the receipt it shows.') }}
    </p>

    @if ($this->enrolmentCode !== null)
        <x-filament::section icon="heroicon-o-key" icon-color="warning">
            <x-slot name="heading">{{ __('Enrolment code for :name', ['name' => $this->enrolmentFor]) }}</x-slot>
            <p class="text-sm">{{ __('Type this code on the display within 10 minutes. It works once and is shown only now.') }}</p>
            <p class="mt-2 font-mono text-2xl tracking-widest" data-enrolment-code>{{ $this->enrolmentCode }}</p>
            <x-filament::button class="mt-3" color="gray" wire:click="hideCode">{{ __('Hide the code') }}</x-filament::button>
        </x-filament::section>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
