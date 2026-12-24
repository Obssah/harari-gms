{{-- The code that confirms the account's email address (ADR-0046; issue #1135), after sign-up with an address or from the account page. The address is shown with its name part hidden, to its signed-in holder only. "Later" is allowed: the account works without a confirmed address, but that address then opens nothing. --}}
<x-citizen.layout :title="__('account.email.confirm_title')" :band="true">
    <div class="wrap narrow auth-card">
        <span class="card-art card-art-teal"><x-citizen.spot name="account" /></span>
        <h1>{{ __('account.email.confirm_title') }}</h1>
        @if ($made)
            <p class="notice notice-ok" role="status" data-account="made">{{ __('account.email.made') }}</p>
        @endif
        <p data-account="sent-to">{{ __('account.email.confirm_lead', ['address' => $address]) }}</p>
        @if ($errors->any())
            <div class="notice notice-danger" role="alert" data-account="error">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif
        <form class="form" method="post" action="{{ route('citizen.account.email.confirm') }}" data-account="confirm-form">
            @csrf
            <div class="field">
                <label for="code">{{ __('account.reset.code') }}</label>
                <input class="code-input" id="code" name="code" type="text" required maxlength="16" inputmode="numeric" autocomplete="one-time-code" @error('code') aria-invalid="true" @enderror>
            </div>
            <button class="button" type="submit" data-checking="{{ __('track.checking') }}">{{ __('account.email.confirm_submit') }}</button>
        </form>
        <p class="auth-again"><a href="{{ route('citizen.account') }}" data-account="later">{{ __('account.email.later') }}</a></p>
        <p class="hint auth-note">{{ __('account.email.spam') }}</p>
    </div>
</x-citizen.layout>
