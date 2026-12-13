{{-- The page a letter's QR code opens (issue #278; Q104), in the citizen layout (Q237). --}}
<x-citizen.layout :title="__('letters.check.title')">
    <div class="wrap">
        <h1>{{ __('letters.check.title') }}</h1>
        <p><code>{{ $code }}</code></p>
        @if ($found === null)
            <p class="notice notice-warn" data-check="not-found">{{ __('api.letter.not_found') }}</p>
        @else
            <p class="notice notice-ok" data-check="found">{{ __('letters.check.found', ['date' => $date]) }}</p>
            @if ($found['current'])
                <p data-check="current">{{ __('letters.check.current') }}</p>
            @else
                <p class="notice notice-warn" data-check="replaced">{{ __('letters.check.replaced') }}</p>
            @endif
            <p class="code">{{ __('letters.check.hash', ['hash' => $found['content_sha256']]) }}</p>
        @endif
    </div>
</x-citizen.layout>
