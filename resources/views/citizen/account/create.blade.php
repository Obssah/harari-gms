{{-- Create a citizen account (ADR-0046; issue #1118; Q302): a name, a phone number and a password, and an email address if the citizen gives one. No SMS code is asked while SMS is not connected. Only the name is put back into the form; the number, the address and the password never are. The same raised card as the sign-in page (ADR-0044). --}}
<x-citizen.layout :title="__('account.create.title')" :band="true">
    <div class="wrap narrow auth-card">
        <span class="card-art card-art-teal"><x-citizen.spot name="account" /></span>
        <h1>{{ __('account.create.title') }}</h1>
        <p>{{ __('account.create.lead') }}</p>
        @if ($errors->any())
            <div class="notice notice-danger" role="alert" data-account="error">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif
        <form class="form" method="post" action="{{ route('citizen.account.create.send') }}" data-account="create-form" @if ($checkNeeded) data-proof-of-work="{{ url('api/v1/challenge') }}" @endif>
            @csrf
            <div class="field">
                <label for="name">{{ __('account.create.name') }}</label>
                <p class="hint" id="name-hint">{{ __('account.create.name_hint') }}</p>
                <input id="name" name="name" type="text" required maxlength="100" autocomplete="name" value="{{ old('name') }}" aria-describedby="name-hint" @error('name') aria-invalid="true" @enderror>
            </div>
            <div class="field">
                <label for="phone">{{ __('account.sign_in.phone') }}</label>
                <p class="hint" id="phone-hint">{{ __('account.sign_in.phone_hint') }}</p>
                <input id="phone" name="phone" type="tel" required maxlength="32" inputmode="tel" autocomplete="off" aria-describedby="phone-hint" @error('phone') aria-invalid="true" @enderror>
            </div>
            <div class="field">
                <label for="email">{{ __('account.create.email') }} <span class="optional">({{ __('account.create.optional') }})</span></label>
                <p class="hint" id="email-hint">{{ __('account.create.email_hint') }}</p>
                <input id="email" name="email" type="email" maxlength="254" autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="email-hint" @error('email') aria-invalid="true" @enderror>
            </div>
            <div class="field">
                <label for="password">{{ __('account.create.password') }}</label>
                <p class="hint" id="password-hint">{{ __('account.create.password_hint') }}</p>
                <div class="password-row">
                    <input id="password" name="password" type="password" required minlength="8" maxlength="128" autocomplete="new-password" aria-describedby="password-hint" @error('password') aria-invalid="true" @enderror>
                    <button class="password-show" type="button" hidden aria-pressed="false" aria-controls="password" data-show-password data-hide="{{ __('account.create.hide') }}">{{ __('account.create.show') }}</button>
                </div>
            </div>
            <p class="notice notice-warn" data-account="no-email">{{ __('account.create.no_email') }}</p>
            @if ($checkNeeded)
                <input type="hidden" name="altcha" value="">
            @endif
            <button class="button" type="submit" data-checking="{{ __('track.checking') }}">{{ __('account.create.submit') }}</button>
        </form>
        @if ($checkNeeded)
            <script src="{{ \App\Support\Assets::url('js/proof-of-work.js') }}" nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" defer></script>
        @endif
        <p class="auth-again">{{ __('account.create.have_account') }} <a href="{{ route('citizen.sign-in') }}" data-account="to-sign-in">{{ __('account.sign_in.sign_in') }}</a></p>
        <p class="hint auth-strip auth-strip-end"><span class="auth-strip-icon"><x-citizen.icon name="mask" /></span><span>{{ __('account.sign_in.anonymous_hint') }} <a href="{{ route('citizen.track') }}">{{ __('account.sign_in.track_link') }}</a></span></p>
    </div>
</x-citizen.layout>
