<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('desk_display.title') }} · {{ __('brand.system') }}</title>
    <link rel="stylesheet" href="{{ \App\Support\Assets::url('css/citizen.css') }}">
    <x-locale-meta />
</head>
<body class="desk-screen">
    {{-- The page a walk-in desk's citizen display keeps open (C14; ADR-0030; issue #623). In the citizen site's look (design refresh, issue #1000): the site's mark in a slim header and each state as a large card; no links, so the screen cannot be led away from this page. --}}
    <header class="site-header desk-header">
        <div class="wrap">
            <span class="wordmark">
                <x-citizen.mark />
                <span class="wordmark-text">
                    <span class="wordmark-region">{{ __('brand.region') }}</span>
                    <span class="wordmark-name">{{ __('brand.system') }}</span>
                </span>
            </span>
            @if ($display !== null)
                <p class="desk-name" data-display-name>{{ __('desk_display.name', ['name' => $display['name']]) }}</p>
            @endif
        </div>
    </header>
    <main class="desk-main" data-site="citizen" data-desk-display
          data-enrol-url="{{ route('citizen.desk-display.enrol') }}"
          data-receipt-url="{{ route('citizen.desk-display.receipt') }}"
          data-enrolled="{{ $display === null ? '0' : '1' }}"
          data-receipt-texts="{{ json_encode($receiptTexts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) }}">
        <h1 class="visually-hidden">{{ __('desk_display.title') }}</h1>

        <section class="desk-view" data-view="unsupported" hidden>
            <span class="card-icon card-icon-warn"><x-citizen.icon name="alert" /></span>
            <p>{{ __('desk_display.unsupported') }}</p>
        </section>

        <section class="desk-view" data-view="enrol" hidden>
            <span class="card-icon"><x-citizen.icon name="key" /></span>
            <p class="notice notice-warn" data-lost hidden>{{ __('desk_display.lost') }}</p>
            <p>{{ __('desk_display.enrol.intro') }}</p>
            <form class="form desk-enrol" data-enrol-form>
                <div class="field">
                    <label for="enrolment-code">{{ __('desk_display.enrol.code') }}</label>
                    <input class="code-input" id="enrolment-code" name="code" required maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false">
                </div>
                <button class="button" type="submit">{{ __('desk_display.enrol.submit') }}</button>
                <p class="notice notice-danger" data-enrol-failed role="alert" hidden>{{ __('desk_display.enrol.failed') }}</p>
            </form>
        </section>

        <section class="desk-view desk-ready" data-view="ready" hidden>
            <span class="desk-ready-icon"><x-citizen.icon name="desk" /></span>
            <p>{{ __('desk_display.ready') }}</p>
        </section>

        <section class="desk-view desk-receipt" data-view="receipt" hidden aria-live="assertive">
            <span class="card-icon card-icon-ok"><x-citizen.icon name="check" /></span>
            <h2 data-receipt-heading></h2>
            <p data-receipt-intro></p>
            <p class="desk-code" data-receipt-code></p>
            <p class="hint" data-receipt-clears></p>
            <button class="button" type="button" data-receipt-done></button>
        </section>

        <section class="desk-view" data-view="failed" hidden role="alert">
            <span class="card-icon card-icon-warn"><x-citizen.icon name="alert" /></span>
            <p>{{ __('desk_display.failed') }}</p>
        </section>
    </main>
    <script src="{{ asset('desk-display.js') }}" nonce="{{ Vite::cspNonce() }}"></script>
</body>
</html>
