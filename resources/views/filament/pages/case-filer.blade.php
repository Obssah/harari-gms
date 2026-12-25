<div class="text-sm">
    @if ($filer === null)
        <p>{{ __('You are no longer the officer on this case, so you do not see who filed it.') }}</p>
    @else
        <dl class="grid grid-cols-1 gap-2 sm:grid-cols-2">
            <div><dt class="font-medium">{{ __('Name') }}</dt><dd>{{ $filer->name ?? __('No name given') }}</dd></div>
            <div><dt class="font-medium">{{ __('Phone') }}</dt><dd class="font-mono">{{ $filer->phone }}</dd></div>
        </dl>
        {{-- Whether an SMS code ever proved the number (ADR-0046; issue #1141). --}}
        @if ($filer->phoneProved)
            <p class="mt-3" data-filer-phone="proved"><x-filament::badge color="success">{{ __('Number proved by SMS code') }}</x-filament::badge></p>
        @else
            <div class="mt-3" data-filer-phone="unproved">
                <x-filament::badge color="warning">{{ __('Number not proved') }}</x-filament::badge>
                <p class="mt-2">{{ __('The filer typed this number when they made their account. No SMS code has proved that it is theirs, so it may belong to someone else. Before you share anything about the case by phone, make sure you are speaking to the person who filed.') }}</p>
            </div>
        @endif
    @endif
</div>
