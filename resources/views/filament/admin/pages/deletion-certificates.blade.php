<x-filament-panels::page>
    <p class="text-sm">
        {{ __('When a closed case has been kept for its retention period, and no legal hold covers it, the daily retention run deletes what it held about the people involved and keeps only a tombstone. Each deletion leaves a certificate: the counts of what was deleted, never the content, and a SHA-256 hash checked again each time this page is read. A downloaded certificate holds the exact text that was hashed, so anyone can check it.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
