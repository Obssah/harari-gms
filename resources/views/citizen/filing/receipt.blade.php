{{-- Screen A15: the receipt, shown once in this session for 30 minutes (issue #862; Q246), and one copy of it by SMS or email (issue #882; Q141, Q256); a note that a signed-in filing is in My grievances (issue #886; Q258); and that a named official cannot see it (A09; issue #950). While SMS is paused the copy goes by email only; with no copy asked for, the page ends by asking the filer to copy the code or take a screenshot (issue #1260). --}}
<x-citizen.layout :title="__('filing.receipt.title')" :band="true">
    <div class="wrap narrow">
        <span class="card-art card-art-gold"><x-citizen.spot name="receipt" /></span>
        <h1>{{ __('filing.receipt.title') }}</h1>
        <p class="notice notice-warn" data-filing="save">{{ __('filing.receipt.save') }}</p>
        <dl class="facts receipt" data-filing="receipt">
            <dt>{{ __('filing.receipt.code') }}</dt>
            <dd><code class="receipt-code" translate="no">{{ $filed['receipt'] }}</code></dd>
            <dt>{{ __('filing.receipt.tag') }}</dt>
            <dd><code translate="no">{{ $filed['notice_tag'] }}</code></dd>
            <dt>{{ __('filing.receipt.reference') }}</dt>
            <dd translate="no">{{ $filed['reference'] }}</dd>
        </dl>
        <p class="hint">{{ __('filing.receipt.tag_hint') }}</p>
        <p class="hint">{{ __('filing.receipt.pin_hint') }}</p>
        <p class="hint" data-filing="never-asked">{{ __('receipt_sheet.never') }}</p>
        @if (isset($filed['excluded']))
            <p class="notice notice-info" data-filing="excluded">{{ __('filing.receipt.excluded') }}</p>
        @endif
        <form class="receipt-pdf" method="post" action="{{ route('citizen.filing.sheet') }}">
            @csrf
            <button class="button button-cta" type="submit"><x-citizen.icon name="download" /> {{ __('filing.receipt.pdf') }}</button>
        </form>
        @php
            $emailOnly = $copyChannels === ['email'];
        @endphp
        <div class="copy" id="copy" data-filing="copy">
            <h2>{{ __($emailOnly ? 'filing.copy.title_email' : 'filing.copy.title') }}</h2>
            @if (isset($filed['copied']))
                <p class="notice notice-ok" role="status" data-filing="copied">{{ __('filing.copy.sent.'.$filed['copied']) }}</p>
                @error('copy')
                    <p class="hint" data-filing="copy-note">{{ $message }}</p>
                @enderror
            @else
                <p>{{ __($emailOnly ? 'filing.copy.text_email' : 'filing.copy.text') }}</p>
                <p class="notice notice-warn" data-filing="copy-warn">{{ __($emailOnly ? 'filing.copy.warn_email' : 'filing.copy.warn') }}</p>
                <form class="form" method="post" action="{{ route('citizen.filing.copy') }}" data-filing="copy-form">
                    @csrf
                    @include('citizen.form-key')
                    @if ($emailOnly)
                        <input type="hidden" name="channel" value="email">
                    @else
                        <fieldset class="field">
                            <legend>{{ __('filing.copy.channel') }}</legend>
                            <div class="options">
                                @foreach ($copyChannels as $option)
                                    <label class="option"><input type="radio" name="channel" value="{{ $option }}" @checked(old('channel', $copyChannels[0]) === $option)> {{ __('filing.how.contact.'.$option) }}</label>
                                @endforeach
                            </div>
                        </fieldset>
                    @endif
                    <div class="field">
                        <label for="copy-contact">{{ __($emailOnly ? 'filing.how.contact_email' : 'filing.how.contact') }}</label>
                        <input id="copy-contact" name="contact" type="{{ $emailOnly ? 'email' : 'text' }}" maxlength="254" autocomplete="off" inputmode="email" value="{{ old('contact', '') }}" aria-invalid="{{ $errors->has('copy') ? 'true' : 'false' }}" @error('copy') aria-describedby="copy-error" @enderror>
                        @error('copy')
                            <p class="error" id="copy-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                    <button class="button button-quiet" type="submit">{{ __('filing.copy.send') }}</button>
                </form>
            @endif
        </div>
        <h2>{{ __('filing.receipt.next') }}</h2>
        <p>{{ __('filing.receipt.next_text') }}</p>
        @if (isset($filed['account']))
            <p class="notice notice-ok" data-filing="account">{{ __('filing.receipt.account') }} <a href="{{ route('citizen.account') }}">{{ __('filing.receipt.account_link') }}</a></p>
        @endif
        <ul class="page-list-plain">
            <li><a href="{{ route('citizen.track.case') }}">{{ __('filing.receipt.see') }}</a></li>
            <li><a href="{{ route('citizen.track.case') }}" data-filing="add-files">{{ __('filing.receipt.files') }}</a></li>
        </ul>
        @unless (isset($filed['copied']))
            <p class="notice notice-warn" role="note" data-filing="keep">{{ __('filing.receipt.keep') }}</p>
        @endunless
        <form method="post" action="{{ route('citizen.filing.done') }}">
            @csrf
            <button class="button button-quiet" type="submit" data-filing="done">{{ __('filing.receipt.done') }}</button>
        </form>
    </div>
</x-citizen.layout>
