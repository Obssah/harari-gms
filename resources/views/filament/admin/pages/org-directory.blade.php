<x-filament-panels::page>
    <p class="text-sm">
        {{ __('The offices and units that cases are routed to. Write names in English; their translations are approved in the translation editor. An office or unit that is no longer used is made not active, never deleted.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
