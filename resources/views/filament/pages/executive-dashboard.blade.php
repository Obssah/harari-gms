<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Cases by the month they were filed, Addis Ababa time. A count under 5 is hidden, and sometimes one more so that a hidden count cannot be worked out from the others. A rate over fewer than 5 cases is not shown. No case or person can be seen here.') }}
    </p>
    {{ $this->table }}

    <p class="text-sm">
        @if ($this->builtAt === null)
            {{ __('The figures have not been built yet. They are rebuilt every night.') }}
        @else
            {{ __('Figures as of :at. They are rebuilt every night.', ['at' => $this->builtAt]) }}
        @endif
    </p>
</x-filament-panels::page>
