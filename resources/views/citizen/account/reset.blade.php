{{-- A forgotten password, step 2 (ADR-0046; issue #1135): the 6-digit code from the email and a new password. The page does not say whether a code was sent. Neither the code nor the password is put back after a refusal. --}}
<x-citizen.layout :title="__('account.reset.title')" :band="true">
    <div class="wrap narrow auth-card">
        <span class="card-art card-art-gold"><x-citizen.spot name="account" /></span>
        <h1>{{ __('account.reset.title') }}</h1>
        <p>{{ __('account.reset.lead') }}</p>
        @if ($errors->any())
            <div class="notice notice-danger" role="alert" data-account="error">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif
        <form class="form" method="post" action="{{ route('citizen.password.finish') }}" data-account="reset-form">
            @csrf
            <div class="field">
                <label for="code">{{ __('account.reset.code') }}</label>
                <input class="code-input" id="code" name="code" type="text" required maxlength="16" inputmode="numeric" autocomplete="one-time-code" @error('code') aria-invalid="true" @enderror>
            </div>
            <div class="field">
                <label for="password">{{ __('account.reset.password') }}</label>
                <p class="hint" id="password-hint">{{ __('account.create.password_hint') }}</p>
                <div class="password-row">
                    <input id="password" name="password" type="password" required minlength="8" maxlength="128" autocomplete="new-password" aria-describedby="password-hint" @error('password') aria-invalid="true" @enderror>
                    <button class="password-show" type="button" hidden aria-pressed="false" aria-controls="password" data-show-password data-hide="{{ __('account.create.hide') }}">{{ __('account.create.show') }}</button>
                </div>
            </div>
            <button class="button" type="submit" data-checking="{{ __('track.checking') }}">{{ __('account.reset.submit') }}</button>
        </form>
        <p class="auth-again">{{ __('account.reset.again') }} <a href="{{ route('citizen.password.forgot') }}" data-account="new-code">{{ __('account.reset.again_link') }}</a></p>
    </div>
</x-citizen.layout>
