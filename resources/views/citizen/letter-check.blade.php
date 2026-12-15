{{-- The page a letter's QR code opens (issue #278; Q104), in the citizen layout (Q237). A raised card on the band: a green tick when the letter is genuine and the newest copy, a gold warning when it is not; the code as a chip and the fingerprint in a box (design refresh, issue #998). --}}
<x-citizen.layout :title="__('letters.check.title')" :band="true">
    <div class="wrap narrow letter-card">
        @if ($found !== null && $found['current'])
            <span class="card-icon card-icon-ok"><x-citizen.icon name="check" /></span>
        @else
            <span class="card-icon card-icon-warn"><x-citizen.icon name="alert" /></span>
        @endif
        <h1>{{ __('letters.check.title') }}</h1>
        <p class="letter-code"><span class="hint">{{ __('letters.check.code') }}</span> <code>{{ $code }}</code></p>
        @if ($found === null)
            <p class="notice notice-warn" data-check="not-found">{{ __('api.letter.not_found') }}</p>
        @else
            <p class="notice notice-ok" data-check="found">{{ __('letters.check.found', ['date' => $date]) }}</p>
            @if ($found['current'])
                <p class="letter-current" data-check="current"><x-citizen.icon name="check" /><span>{{ __('letters.check.current') }}</span></p>
            @else
                <p class="notice notice-warn" data-check="replaced">{{ __('letters.check.replaced') }}</p>
            @endif
            <p class="code letter-hash">{{ __('letters.check.hash', ['hash' => $found['content_sha256']]) }}</p>
        @endif
    </div>
</x-citizen.layout>
