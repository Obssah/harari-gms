{{-- A forgotten password, step 1 (ADR-0046; issue #1135): the mobile number of the account, in the same +251 box as sign-in; never its email address, which only receives the code (ADR-0050; issue #1254). The page answers the same for every input, and nothing typed is put back. While an administrator has paused email (D16) there is no form, because no code would come. --}}
<x-citizen.layout :title="__('account.forgot.title')" :band="true">
    <div class="wrap narrow auth-card has-side">
        <h1>{{ __('account.forgot.title') }}</h1>
        @if ($errors->any())
            <div class="notice notice-danger" role="alert" data-account="error">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif
        @if ($emailOpen)
            <p>{{ __('account.forgot.lead') }}</p>
            <form class="form" method="post" action="{{ route('citizen.password.start') }}" data-account="forgot-form" @if ($checkNeeded) data-proof-of-work="{{ url('api/v1/challenge') }}" @endif>
                @csrf
                <x-citizen.phone-field id="forgot-phone" error="login" autocomplete="username" />
                @if ($checkNeeded)
                    <input type="hidden" name="altcha" value="">
                @endif
                <button class="button" type="submit" data-checking="{{ __('track.checking') }}">{{ __('account.forgot.submit') }}</button>
            </form>
            @if ($checkNeeded)
                <script src="{{ \App\Support\Assets::url('js/proof-of-work.js') }}" nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" defer></script>
            @endif
            <p class="notice notice-info" data-account="no-email">{{ __('account.forgot.no_email') }}</p>
        @else
            <p class="notice notice-warn" data-account="email-off">{{ __('account.forgot.email_off') }}</p>
        @endif
        <p class="auth-again"><a href="{{ route('citizen.sign-in') }}" data-account="to-sign-in">{{ __('account.forgot.back') }}</a></p>
        <p class="hint auth-strip auth-strip-end"><span class="auth-strip-icon"><x-citizen.icon name="mask" /></span><span>{{ __('account.sign_in.anonymous_hint') }} <a href="{{ route('citizen.track') }}">{{ __('account.sign_in.track_link') }}</a></span></p>
        <x-citizen.auth-side />
    </div>
</x-citizen.layout>
