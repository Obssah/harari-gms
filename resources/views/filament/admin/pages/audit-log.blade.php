<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Every event on the audit log that you may read, newest first, 50 at a time. Filter by who acted, the case, the action or its start (such as "case"), and the days. A case\'s events show only while you may see the case. Times are in Addis Ababa.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
