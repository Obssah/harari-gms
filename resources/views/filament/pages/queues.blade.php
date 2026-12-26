<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Each queue is a view of the cases you may see, longest-waiting first. Choose a queue in the tabs or the filter. Received and deadline are in both calendars; times are in Addis Ababa.') }}
    </p>

    <x-filament::tabs :label="__('Queue tabs')">
        @foreach ($this->tabs() as $tab)
            <x-filament::tabs.item
                :active="$tab['active']"
                :badge="(string) $tab['count']"
                :badge-color="$tab['color']"
                wire:click="{{ $tab['click'] }}"
            >
                {{ $tab['label'] }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    {{ $this->table }}
</x-filament-panels::page>
