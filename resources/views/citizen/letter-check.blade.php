<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('letters.check.title') }} · {{ __('brand.system') }}</title>
    <x-locale-meta />
</head>
<body>
    {{-- The page a letter's QR code opens (issue #278; Q104). Styled with the citizen pages (A01–A30) in Phase 2. --}}
    <main data-site="citizen">
        <h1>{{ __('letters.check.title') }}</h1>
        <p><code>{{ $code }}</code></p>
        @if ($found === null)
            <p data-check="not-found">{{ __('api.letter.not_found') }}</p>
        @else
            <p data-check="found">{{ __('letters.check.found', ['date' => $date]) }}</p>
            @if ($found['current'])
                <p data-check="current">{{ __('letters.check.current') }}</p>
            @else
                <p data-check="replaced">{{ __('letters.check.replaced') }}</p>
            @endif
            <p>{{ __('letters.check.hash', ['hash' => $found['content_sha256']]) }}</p>
        @endif
    </main>
</body>
</html>
