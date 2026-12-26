<x-filament-panels::page>
    <p class="text-sm">
        {{ __('File a grievance for a citizen at a desk your role covers, after telling them that the service is free. The citizen types the PIN. The receipt goes only by text to the phone the citizen gives, or to the citizen display you choose: you never see it, and it cannot be printed or sent again. Each filing is recorded in the audit log with your name.') }}
    </p>

    @if ($this->filedReference !== null)
        <x-filament::section :heading="__('Your last filing')">
            <div class="space-y-1 text-sm" @if ($this->receiptSending() || $this->displayWaiting()) wire:poll.10s @endif>
                <p class="font-medium">{{ __('Case :reference', ['reference' => $this->filedReference]) }}</p>
                <p>{{ $this->receiptLine() }}</p>
                @if ($this->displayLine() !== null)
                    <p data-display-state>{{ $this->displayLine() }}</p>
                @endif
            </div>
            @if ($this->canAddScan())
                <div class="console-desk-last-actions">
                    <x-filament::button size="sm" color="gray" icon="heroicon-o-arrow-up-tray" wire:click="mountAction('add_scan')">{{ __('Add the scan') }}</x-filament::button>
                </div>
            @endif
        </x-filament::section>
    @endif

    {{-- The prototype's C14 (issue #1199): how the citizen came, beside the Safeguards card. Each choice opens the filing dialog, whose state stays Filament's (TM-5.2). --}}
    <div class="console-desk">
        <x-filament::section class="console-desk-file" :heading="__('Assisted filing')" :description="__('Choose how the citizen came. The form asks for the desk, the language for the case, what happened, the category and its questions, the office and official the citizen names, who the citizen is (anonymous or confidential), the phone for the receipt, and the PIN, typed by the citizen.')">
            <ul class="console-desk-ways" aria-label="{{ __('How the citizen came') }}">
                @foreach ($this->ways() as $way)
                    <li class="console-desk-way console-desk-way-{{ str_replace('_', '-', $way['name']) }}">
                        <span class="console-desk-way-label">{{ $way['label'] }}</span>
                        <span class="console-desk-way-about">{{ $way['about'] }}</span>
                        @if ($way['channel'] !== null)
                            <x-filament::button size="sm" icon="heroicon-o-pencil-square" wire:click="mountAction('file', {{ \Illuminate\Support\Js::from(['channel' => $way['channel']]) }})">{{ __('File for a citizen') }}</x-filament::button>
                        @elseif ($way['url'] !== null)
                            <x-filament::link :href="$way['url']" icon="heroicon-m-phone" size="sm">{{ __('Open Call-backs') }}</x-filament::link>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>

        <x-filament::section class="console-desk-safeguards" :heading="__('Safeguards')">
            <ul class="console-desk-safeguard-list">
                @foreach ($this->safeguards() as $safeguard)
                    <li>{{ $safeguard }}</li>
                @endforeach
            </ul>
        </x-filament::section>
    </div>
</x-filament-panels::page>
