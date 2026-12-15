<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Citizens who sent CALL to the short code, oldest first. Show a number only to call it, call in the language given, and file at the desk page on the citizen\'s behalf. Close each request once done: the number is wiped. A request not closed in 14 days is wiped. Times are in Addis Ababa.') }}
    </p>

    @unless ($this->takes())
        <p class="text-sm">{{ __('Call-backs are taken by the intake clerks of a regional office.') }}</p>
    @endunless

    @if ($this->shownNumber !== null)
        <p class="text-lg font-semibold" role="status">
            {{ __('Call') }} <span dir="ltr">{{ $this->shownNumber }}</span>
        </p>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
