<x-filament-panels::page>
    <p class="text-sm">
        {{ __('A role is in force only after a second administrator approves it: never the one who asked, and never the person it is for. Each step takes a fresh authenticator code.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
