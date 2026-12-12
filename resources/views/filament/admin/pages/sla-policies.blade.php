<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Each case keeps the policy version it was registered under. Publishing a version takes a reason and a fresh authenticator code, and applies to cases registered from then on.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
