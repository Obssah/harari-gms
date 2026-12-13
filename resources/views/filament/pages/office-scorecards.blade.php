<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Each office over the months chosen, by the month a case was filed, Addis Ababa time. A count under 5 is hidden, and sometimes one more so that a hidden count cannot be worked out from the others. A rate over fewer than 5 cases, or 5 appeals for the appeals upheld, is not shown. Corrective actions are counted as they are: open and overdue now, done or dropped in the period.') }}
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
