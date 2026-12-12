<x-filament-panels::page>
    <p class="text-sm">
        {{ __('A new role is asked for on Role requests and approved by a second administrator. Ending a role or disabling an account takes a reason and a fresh authenticator code. You cannot change your own account here.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
