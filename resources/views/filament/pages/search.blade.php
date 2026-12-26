<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Search by a case reference, or by words, part of a word or a near spelling from the description. You find only the cases you may see, up to 100, the best first. Narrow the hits by state, lead office or the days the case was filed in the filters. Times and days are in Addis Ababa.') }}
    </p>

    {{-- Words typed in the top bar's search box arrive here through sessionStorage, never in the address (issue #1175). --}}
    <div hidden x-data
        x-init="const q = sessionStorage.getItem(@js(\App\Filament\Support\ConsoleTopbar::SEARCH_KEY)); if (q) { sessionStorage.removeItem(@js(\App\Filament\Support\ConsoleTopbar::SEARCH_KEY)); $wire.set('tableSearch', q) }"></div>

    {{ $this->table }}
</x-filament-panels::page>
