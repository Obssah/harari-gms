<x-filament-panels::page>
    <p class="text-sm">
        {{ __('A reset is for someone who lost both their authenticator app and their recovery codes. One administrator asks and a second approves: never the one who asked, and never the person. Each step takes a fresh authenticator code. No administrator sets or sees the new password: the person chooses it from a one-use link sent to their work e-mail address.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
