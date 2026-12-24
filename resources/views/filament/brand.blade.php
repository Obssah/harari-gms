{{-- The consoles' brand (console design refresh): the regional emblem (ADR-0045) beside the name. --}}
<span class="console-brand" data-console="{{ $console }}">
    <x-citizen.mark class="console-mark" />
    <span class="console-brand-text">
        <span class="console-brand-region">{{ __('brand.region') }}</span>
        <span class="console-brand-name">
            {{ __('Grievance Management') }}
            <span class="console-brand-tag">{{ $console === 'admin' ? __('Admin') : __('Staff') }}</span>
        </span>
    </span>
</span>
