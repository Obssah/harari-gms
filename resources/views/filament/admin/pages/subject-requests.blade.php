<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Requests from people to use their data-protection rights: to be informed, to see, correct or erase their data, to restrict or object to its use, or to take it with them. Each is due 30 days after it was received and may be extended once. A filer\'s own request from the citizen site arrives here by itself. The DPO keeps the register; auditors read it. Every change is recorded in the audit log. ⚠ The 30 days need legal confirmation.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
