<x-filament-panels::page>
    <p class="text-sm">
        {{ __('File a grievance for a citizen at a desk your role covers, after telling them that the service is free. The citizen types the PIN. The receipt goes only by text to the phone the citizen gives: you never see it, and it cannot be printed or sent again. Each filing is recorded in the audit log with your name.') }}
    </p>

    @if ($this->filedReference !== null)
        <x-filament::section :heading="__('Your last filing')">
            <div class="space-y-1 text-sm" @if ($this->receiptSending()) wire:poll.10s @endif>
                <p class="font-medium">{{ __('Case :reference', ['reference' => $this->filedReference]) }}</p>
                <p>{{ $this->receiptLine() }}</p>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
