<x-filament-panels::page>
    <p class="text-sm">
        {{ __('How long each retention class keeps a closed case before it becomes a tombstone: the case keeps its reference, category, office, closing date and closure reason, and nothing else. Cases under a legal hold wait. ⚠ These periods are working values until they are legally confirmed.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
