<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Requests to reveal who filed a confidential case, on the cases you see, newest first. A supervisor and the DPO, neither the person who asked, each approve with a fresh code; the person who asked then sees the identity once, within 24 hours. Times are in Addis Ababa.') }}
    </p>

    @php($revealed = $this->revealed())
    @if ($revealed !== null)
        <section class="rounded-lg border border-danger-600 p-4 text-sm" role="alert">
            <h2 class="font-semibold">{{ __('Who filed, shown once') }}</h2>
            <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                <dt>{{ __('Name') }}</dt>
                <dd>{{ $revealed->name }}</dd>
                @if ($revealed->representedPerson !== null)
                    <dt>{{ __('Filed for') }}</dt>
                    <dd>{{ $revealed->representedPerson }}</dd>
                @endif
            </dl>
            <p class="mt-2">{{ __('This is not kept anywhere and will not show again. Do not copy it into the case, a note or a message.') }}</p>
        </section>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
