<x-filament-panels::page>
    <p class="text-sm">
        {{ __('A new staff account is made only after a second administrator approves it: never the one who asked. Each step takes a fresh authenticator code. No administrator sets or sees the password: the person chooses it from a one-use link sent by e-mail.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
