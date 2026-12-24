{{-- Screen A05: sign in with a phone number or a confirmed email address and the account's password (ADR-0046; issue #1118), with a phone code as a second way while SMS is open (issue #884; Q145, Q147, Q257), or with Fayda when it is set up (issue #888; Q259). While an administrator has paused SMS the page offers no code and says nothing of SMS (D16; issue #1108). Nothing typed is put back into the form. A raised card on the band, the code in a large field and Fayda in its own panel (design refresh, issue #996). --}}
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
            <p>{{ __('account.sign_in.password_lead') }}</p>
            <form class="form" method="post" action="{{ route('citizen.sign-in.password') }}" data-account="password-form" @if ($passwordCheck) data-proof-of-work="{{ url('api/v1/challenge') }}" @endif>
                @csrf
                <div class="field">
                    <label for="login">{{ __('account.sign_in.login') }}</label>
                    <p class="hint" id="login-hint">{{ __('account.sign_in.login_hint') }}</p>
                    <input id="login" name="login" type="text" required maxlength="254" autocomplete="username" autocapitalize="none" spellcheck="false" aria-describedby="login-hint" @error('login') aria-invalid="true" @enderror>
                </div>
                <div class="field">
                    <label for="password">{{ __('account.create.password') }}</label>
                    <div class="password-row">
                        <input id="password" name="password" type="password" required maxlength="128" autocomplete="current-password" @error('login') aria-invalid="true" @enderror>
                        <button class="password-show" type="button" hidden aria-pressed="false" aria-controls="password" data-show-password data-hide="{{ __('account.create.hide') }}">{{ __('account.create.show') }}</button>
                    </div>
                </div>
                @if ($passwordCheck)
                    <input type="hidden" name="altcha" value="">
                @endif
                <button class="button" type="submit" data-checking="{{ __('track.checking') }}">{{ __('account.sign_in.sign_in') }}</button>
            </form>
            <p class="auth-again auth-forgot"><a href="{{ route('citizen.password.forgot') }}" data-account="to-forgot">{{ __('account.forgot.link') }}</a></p>
            <p class="auth-again">{{ __('account.sign_in.no_account') }} <a href="{{ route('citizen.account.create') }}" data-account="to-create">{{ __('site.create_account') }}</a></p>
            @if ($smsOpen)
                {{-- The older way in stays while SMS is open on the Channels page (D16; issue #1108): a code to the number. --}}
                <details class="auth-other" data-account="sms-way" @if ($checkNeeded || $errors->has('phone')) open @endif>
                    <summary>{{ __('account.sign_in.sms_way') }}</summary>
                    <p>{{ __('account.sign_in.lead') }}</p>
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
                        <button class="button button-quiet" type="submit" data-checking="{{ __('track.checking') }}">{{ __('account.sign_in.send_code') }}</button>
                    </form>
                </details>
            @endif
            @if ($checkNeeded || $passwordCheck)
                <script src="{{ \App\Support\Assets::url('js/proof-of-work.js') }}" nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" defer></script>
            @endif
            <p class="hint auth-strip auth-strip-end"><span class="auth-strip-icon"><x-citizen.icon name="mask" /></span><span>{{ __('account.sign_in.anonymous_hint') }} <a href="{{ route('citizen.track') }}">{{ __('account.sign_in.track_link') }}</a></span></p>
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
