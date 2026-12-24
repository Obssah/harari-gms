{{-- Screen A15: the receipt, shown once in this session for 30 minutes (issue #862; Q246): the code to keep, large, and the grievance number left to the PDF and the track page (ADR-0042; audit F6); and one copy of it by SMS or email (issue #882; Q141, Q256); a note that a signed-in filing is in My grievances (issue #886; Q258); and that a named official cannot see it (A09; issue #950). --}}
<x-citizen.layout :title="__('filing.receipt.title')" :band="true">
    <div class="wrap narrow">
        <h1>{{ __('filing.receipt.title') }}</h1>
        @if (isset($filed['excluded']))
            <p data-filing="excluded">{{ __('filing.receipt.excluded') }}</p>
        @endif
        {{-- One thing to keep: the code, large, with the one main action under it (ADR-0042; audit F6). --}}
        <section class="receipt" data-filing="receipt" aria-labelledby="receipt-title">
            <h2 class="receipt-label" id="receipt-title">{{ __('filing.receipt.code') }}</h2>
            <p class="receipt-line"><code class="receipt-code" translate="no">{{ $filed['receipt'] }}</code></p>
            <p data-filing="save">{{ __('filing.receipt.keep', ['minutes' => \App\Http\Controllers\Citizen\FilingWizard::RECEIPT_MINUTES]) }}</p>
            <form class="receipt-pdf" method="post" action="{{ route('citizen.filing.sheet') }}">
                @csrf
                <button class="button" type="submit"><x-citizen.icon name="download" /> {{ __('filing.receipt.pdf') }}</button>
            </form>
        </section>
        <p class="hint">{{ __('filing.receipt.pin_hint') }}</p>
        <p class="hint" data-filing="never-asked">{{ __('receipt_sheet.never') }}</p>
        <h2>{{ __('filing.receipt.next') }}</h2>
        <p>{{ __('filing.receipt.next_text') }}</p>
        @if (isset($filed['account']))
            <p class="notice notice-ok" data-filing="account">{{ __('filing.receipt.account') }} <a href="{{ route('citizen.account') }}">{{ __('filing.receipt.account_link') }}</a></p>
        @endif
        <ul class="link-list">
            <li><a href="{{ route('citizen.track.case') }}">{{ __('filing.receipt.see') }}</a></li>
            <li><a href="{{ route('citizen.track.case') }}" data-filing="add-files">{{ __('filing.receipt.files') }}</a></li>
        </ul>
        <h2>{{ __('filing.receipt.messages') }}</h2>
        <p>{{ __('filing.receipt.tag_hint') }}</p>
        <p class="receipt-tag">{{ __('filing.receipt.tag') }}: <code translate="no">{{ $filed['notice_tag'] }}</code></p>
        <div class="copy" id="copy" data-filing="copy">
            <h2>{{ __('filing.copy.title') }}</h2>
            @if (isset($filed['copied']))
                <p class="notice notice-ok" role="status" data-filing="copied">{{ __('filing.copy.sent.'.$filed['copied']) }}</p>
                @error('copy')
                    <p class="hint" data-filing="copy-note">{{ $message }}</p>
                @enderror
            @else
                <p>{{ __('filing.copy.text') }}</p>
                <p class="notice notice-warn" data-filing="copy-warn">{{ __('filing.copy.warn') }}</p>
                <form class="form" method="post" action="{{ route('citizen.filing.copy') }}" data-filing="copy-form">
                    @csrf
                    @include('citizen.form-key')
                    <fieldset class="field">
                        <legend>{{ __('filing.copy.channel') }}</legend>
                        <div class="options">
                            @foreach ($copyChannels as $option)
                                <label class="option"><input type="radio" name="channel" value="{{ $option }}" @checked(old('channel', 'sms') === $option)> {{ __('filing.how.contact.'.$option) }}</label>
                            @endforeach
                        </div>
                    </fieldset>
                    <div class="field">
                        <label for="copy-contact">{{ __('filing.how.contact') }}</label>
                        <input id="copy-contact" name="contact" type="text" maxlength="254" autocomplete="off" inputmode="email" value="{{ old('contact', '') }}" aria-invalid="{{ $errors->has('copy') ? 'true' : 'false' }}" @error('copy') aria-describedby="copy-error" @enderror>
                        @error('copy')
                            <p class="error" id="copy-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                    <button class="button button-quiet" type="submit">{{ __('filing.copy.send') }}</button>
                </form>
            @endif
        </div>
        <form method="post" action="{{ route('citizen.filing.done') }}">
            @csrf
            <button class="button button-secondary" type="submit" data-filing="done">{{ __('filing.receipt.done') }}</button>
        </form>
    </div>
</x-citizen.layout>
