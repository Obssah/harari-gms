<x-filament-panels::page>
    <p class="text-sm">
        {{ __('These are the questions a citizen answers after choosing a category. Write each question in English; its translations are approved in the translation editor. A published version never changes: saving starts the next draft, and cases keep the version they were filed with.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
