{{-- Screen A05: sign in with a phone code (issue #884; Q145, Q147, Q257), or with Fayda when it is set up (issue #888; Q259). While an administrator has paused SMS, no phone form: a notice, the way back to the receipt code and PIN, and Fayda if it is set up (D16; issue #1108). The number is never put back into the form. A raised card on the band, the code in a large field and Fayda in its own panel (design refresh, issue #996). --}}
<x-citizen.layout :title="__('account.sign_in.title')" :band="true">
    <div class="wrap narrow auth-card">
        <span class="card-art card-art-teal"><x-citizen.spot name="account" /></span>
        <h1>{{ __('account.sign_in.title') }}</h1>
        @if (session('status'))
            <p class="notice notice-ok" role="status" data-account="signed-out">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div class="notice notice-danger" role="alert" data-account="error">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif
        @if ($step === 'phone')
            @if ($smsOpen)
                <p>{{ __('account.sign_in.lead') }}</p>
                <p class="hint auth-strip"><span class="auth-strip-icon"><x-citizen.icon name="mask" /></span><span>{{ __('account.sign_in.anonymous_hint') }} <a href="{{ route('citizen.track') }}">{{ __('account.sign_in.track_link') }}</a></span></p>
                <form class="form" method="post" action="{{ route('citizen.sign-in.start') }}" data-account="phone-form" @if ($checkNeeded) data-proof-of-work="{{ url('api/v1/challenge') }}" @endif>
                    @csrf
                    <div class="field">
                        <label for="phone">{{ __('account.sign_in.phone') }}</label>
                        <p class="hint" id="phone-hint">{{ __('account.sign_in.phone_hint') }}</p>
                        <input id="phone" name="phone" type="tel" required maxlength="32" inputmode="tel" autocomplete="off" aria-describedby="phone-hint" @error('phone') aria-invalid="true" @enderror>
                    </div>
                    @if ($checkNeeded)
                        <input type="hidden" name="altcha" value="">
                    @endif
                    <button class="button" type="submit" data-checking="{{ __('track.checking') }}">{{ __('account.sign_in.send_code') }}</button>
                </form>
                @if ($checkNeeded)
                    <script src="{{ \App\Support\Assets::url('js/proof-of-work.js') }}" nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" defer></script>
                @endif
            @else
                <p class="notice notice-warn" data-account="sms-off">{{ __('account.sign_in.sms_off') }}</p>
                <p class="hint auth-strip"><span class="auth-strip-icon"><x-citizen.icon name="mask" /></span><span>{{ __('account.sign_in.anonymous_hint') }} <a href="{{ route('citizen.track') }}">{{ __('account.sign_in.track_link') }}</a></span></p>
            @endif
            @if ($faydaOffered)
                <div class="fayda" data-account="fayda">
                    <div class="kind-head">
                        <span class="kind-icon"><x-citizen.icon name="key" /></span>
                        <h2>{{ __('account.fayda.title') }}</h2>
                    </div>
                    <p>{{ __('account.fayda.lead') }}</p>
                    <form class="form" method="post" action="{{ route('citizen.sign-in.fayda.start') }}" data-account="fayda-form">
                        @csrf
                        <div class="field">
                            <label class="option"><input type="checkbox" name="use_verified_name" value="1"> {{ __('account.fayda.use_name') }}</label>
                            <p class="hint">{{ __('account.fayda.use_name_hint') }}</p>
                        </div>
                        <button class="button button-quiet" type="submit">{{ __('account.fayda.start') }}</button>
                    </form>
                </div>
            @endif
        @else
            <p>{{ __('account.sign_in.code_lead') }}</p>
            <form class="form" method="post" action="{{ route('citizen.sign-in.verify') }}" data-account="code-form">
                @csrf
                <div class="field">
                    <label for="code">{{ __('account.sign_in.code') }}</label>
                    <input class="code-input" id="code" name="code" type="text" required maxlength="16" inputmode="numeric" autocomplete="one-time-code" @error('code') aria-invalid="true" @enderror>
                </div>
                <button class="button" type="submit">{{ __('account.sign_in.sign_in') }}</button>
            </form>
            <p class="auth-again"><a href="{{ route('citizen.sign-in') }}">{{ __('account.sign_in.new_code') }}</a></p>
        @endif
    </div>
</x-citizen.layout>
