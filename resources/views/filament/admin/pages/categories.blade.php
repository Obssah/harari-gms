<x-filament-panels::page>
    <p class="text-sm">
        {{ __('These are the categories a citizen chooses from when filing. Write each name in English; its translations are approved in the translation editor, and a stale one was approved for an English name that has since changed.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
