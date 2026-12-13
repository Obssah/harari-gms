<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('desk_display.title') }} · {{ __('brand.system') }}</title>
    <x-locale-meta />
    <style nonce="{{ Vite::cspNonce() }}">
        body { margin: 0; font-family: system-ui, sans-serif; font-size: 1.25rem; line-height: 1.5; background: #fbf7ef; color: #1f2933; }
        main { max-width: 48rem; margin: 0 auto; padding: 2rem 1rem; }
        [data-receipt-code] { font-family: ui-monospace, monospace; font-size: 2.5rem; letter-spacing: 0.15em; word-break: break-all; }
        input, button { font-size: 1.25rem; padding: 0.5rem 1rem; }
        button { background: #0b5e63; color: #ffffff; border: 0; border-radius: 0.5rem; }
    </style>
</head>
<body>
    {{-- The page a walk-in desk's citizen display keeps open (C14; ADR-0030; issue #623). Styled with the citizen pages in Phase 2. --}}
    <main data-site="citizen" data-desk-display
          data-enrol-url="{{ route('citizen.desk-display.enrol') }}"
          data-receipt-url="{{ route('citizen.desk-display.receipt') }}"
          data-enrolled="{{ $display === null ? '0' : '1' }}"
          data-receipt-texts="{{ json_encode($receiptTexts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) }}">
        <h1>{{ __('desk_display.title') }}</h1>
        @if ($display !== null)
            <p data-display-name>{{ __('desk_display.name', ['name' => $display['name']]) }}</p>
        @endif

        <section data-view="unsupported" hidden>
            <p>{{ __('desk_display.unsupported') }}</p>
        </section>

        <section data-view="enrol" hidden>
            <p data-lost hidden>{{ __('desk_display.lost') }}</p>
            <p>{{ __('desk_display.enrol.intro') }}</p>
            <form data-enrol-form>
                <label for="enrolment-code">{{ __('desk_display.enrol.code') }}</label>
                <input id="enrolment-code" name="code" required maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false">
                <button type="submit">{{ __('desk_display.enrol.submit') }}</button>
                <p data-enrol-failed role="alert" hidden>{{ __('desk_display.enrol.failed') }}</p>
            </form>
        </section>

        <section data-view="ready" hidden>
            <p>{{ __('desk_display.ready') }}</p>
        </section>

        <section data-view="receipt" hidden aria-live="assertive">
            <h2 data-receipt-heading></h2>
            <p data-receipt-intro></p>
            <p data-receipt-code></p>
            <p data-receipt-clears></p>
            <button type="button" data-receipt-done></button>
        </section>

        <section data-view="failed" hidden role="alert">
            <p>{{ __('desk_display.failed') }}</p>
        </section>
    </main>
    <script src="{{ asset('desk-display.js') }}" nonce="{{ Vite::cspNonce() }}"></script>
</body>
</html>
