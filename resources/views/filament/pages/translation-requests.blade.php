<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Citizen text waiting for a translation in the languages you translate, oldest first. You read the text alone, never the case. Write each translation yourself; times are in Addis Ababa.') }}
    </p>

    {{-- A voice note to translate plays here once opened (ADR-0038; issue #973). --}}
    @include('filament.partials.sound-player')

    {{ $this->table }}
</x-filament-panels::page>
