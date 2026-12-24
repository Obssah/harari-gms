{{-- Screens A25, A26: the name on the account and its sign-ins (issue #890; Q151, Q147, Q260). No token or phone number is shown. Header band, the name and the sign-ins each in a card, each sign-in as a row with a device icon (design refresh, issue #996). --}}
<x-citizen.layout :title="__('account.details.title')">
    <div class="page-head">
        <div class="wrap">
            <p class="eyebrow">{{ __('account.eyebrow') }}</p>
            <h1>{{ __('account.details.title') }}</h1>
            <p class="page-lead">{{ __('account.details.lead') }}</p>
            <span class="page-head-art"><x-citizen.spot name="account" /></span>
        </div>
    </div>
    <div class="wrap page-body">
        @if (session('status'))
            <p class="notice notice-ok" role="status" data-account="status">{{ session('status') }}</p>
        @endif
        <div class="account-name account-card" id="name" data-account="name">
            <div class="kind-head">
                <span class="kind-icon"><x-citizen.icon name="people" /></span>
                <h2>{{ __('account.details.name') }}</h2>
            </div>
            <p class="hint">{{ __('account.details.name_hint') }}</p>
            @if ($name === null)
                <p data-account="no-name">{{ __('account.details.no_name') }}</p>
            @endif
            <form class="form" method="post" action="{{ route('citizen.account.name') }}" data-account="name-form">
                @csrf
                <div class="field">
                    <label for="account-name">{{ __('account.details.name_label') }}</label>
                    <input id="account-name" name="name" type="text" maxlength="{{ \App\Http\Controllers\Citizen\AccountDetailsPage::NAME_MAX }}" autocomplete="name" value="{{ old('name', $name ?? '') }}" @error('name') aria-invalid="true" aria-describedby="account-name-error" @enderror>
                    @error('name')
                        <p class="error" id="account-name-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <button class="button" type="submit">{{ __('account.details.save') }}</button>
                @if ($name !== null)
                    <button class="button button-quiet" type="submit" name="clear" value="1" data-account="clear-name">{{ __('account.details.clear') }}</button>
                @endif
            </form>
        </div>
        <div class="sign-ins account-card" id="sign-ins" data-account="sign-ins">
            <div class="kind-head">
                <span class="kind-icon"><x-citizen.icon name="lock" /></span>
                <h2>{{ __('account.details.sign_ins') }}</h2>
            </div>
            <p class="hint">{{ __('account.details.sign_ins_hint') }}</p>
            <ol class="my-cases sign-in-rows">
                @foreach ($signIns as $signIn)
                    <li data-sign-in="{{ $signIn['current'] ? 'current' : 'other' }}">
                        <span class="hand-icon"><x-citizen.icon :name="$signIn['current'] ? 'laptop' : 'phone'" /></span>
                        <div class="sign-in-text">
                            <p><strong>{{ $signIn['current'] ? __('account.details.this_browser') : __('account.details.elsewhere') }}</strong></p>
                            <p class="hint">{{ __('account.details.started', ['date' => $signIn['started']]) }} · {{ __('account.details.used', ['date' => $signIn['used']]) }} · {{ __('account.details.ends', ['date' => $signIn['ends']]) }}</p>
                        </div>
                        @unless ($signIn['current'])
                            <form method="post" action="{{ route('citizen.account.sign-ins.end', ['signIn' => $signIn['id']]) }}">
                                @csrf
                                <button class="button button-quiet" type="submit">{{ __('account.details.end') }}</button>
                            </form>
                        @endunless
                    </li>
                @endforeach
            </ol>
        </div>
        <p class="account-back"><a href="{{ route('citizen.account') }}">{{ __('account.details.back') }}</a></p>
    </div>
</x-citizen.layout>
