<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Ethiopian year :year. Only confirmed holidays count for the clocks, and dates that have passed are read-only.', ['year' => $this->year]) }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
