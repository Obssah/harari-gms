{{-- Screens A04 and A06: how to be known, and for whom (issue #862; Q246); under the account's name when signed in (issue #886; Q258). It comes after the filer's story (ADR-0042; audit F4). The name fields sit under "Confidential" and show only while it is chosen, where the browser can tell; nothing here is sent until the last step. --}}
<x-citizen.layout :title="__('filing.how.title')" :band="true">
    <div class="wrap narrow">
        <x-citizen.steps current="how" />
        <h1>{{ __('filing.how.title') }}</h1>
        <p>{{ __('filing.how.lead') }}</p>
        @php
            $mode = old('mode', $draft['mode'] ?? null);
            $modes = $signedIn ? [...\App\Http\Controllers\Citizen\FilingWizard::MODES, \App\Http\Controllers\Citizen\FilingWizard::IDENTIFIED] : \App\Http\Controllers\Citizen\FilingWizard::MODES;
        @endphp
        <form class="form" method="post" action="{{ route('citizen.filing.how.save') }}">
            @csrf
            <fieldset class="field">
                <legend class="visually-hidden">{{ __('filing.how.mode') }}</legend>
                <div class="modes">
                    @foreach ($modes as $option)
                        <label class="mode" data-mode="{{ $option }}">
                            <span class="mode-pick"><input type="radio" name="mode" value="{{ $option }}" required @checked($mode === $option)> <b>{{ __('filing.how.mode.'.$option) }}</b></span>
                            <span class="hint">{{ __('filing.how.mode.'.$option.($option === 'identified' ? '.signed_in' : '.text')) }}</span>
                        </label>
                        @if ($option === 'confidential')
                            <fieldset class="field confidential" data-filing="confidential">
                                <legend>{{ __('filing.how.details') }}</legend>
                                <p class="hint">{{ __('filing.how.details_hint') }}</p>
                                <div class="field">
                                    <label for="name">{{ __('filing.how.name') }}</label>
                                    <input id="name" name="name" type="text" maxlength="{{ \App\Domain\Intake\ConfidentialIdentity::NAME_MAX }}" autocomplete="name" value="{{ old('name', $draft['name'] ?? '') }}" aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}">
                                    @error('name')
                                        <p class="error" role="alert">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div class="field">
                                    <label for="represented">{{ __('filing.how.represented') }}</label>
                                    <p class="hint" id="represented-hint">{{ __('filing.how.represented_hint') }}</p>
                                    <input id="represented" name="represented" type="text" maxlength="{{ \App\Domain\Intake\ConfidentialIdentity::NAME_MAX }}" autocomplete="off" aria-describedby="represented-hint" value="{{ old('represented', $draft['represented'] ?? '') }}">
                                </div>
                                <fieldset class="field">
                                    <legend>{{ __('filing.how.contact_channel') }}</legend>
                                    <p class="hint">{{ __('filing.how.contact_hint') }}</p>
                                    @php
                                        $channel = old('contact_channel', $draft['contact_channel'] ?? 'sms');
                                    @endphp
                                    <div class="options">
                                        @foreach (['sms', 'email'] as $way)
                                            <label class="option"><input type="radio" name="contact_channel" value="{{ $way }}" @checked($channel === $way)> {{ __('filing.how.contact.'.$way) }}</label>
                                        @endforeach
                                    </div>
                                </fieldset>
                                <div class="field">
                                    <label for="contact">{{ __('filing.how.contact') }}</label>
                                    <input id="contact" name="contact" type="text" maxlength="254" autocomplete="off" inputmode="email" value="{{ old('contact', $draft['contact'] ?? '') }}" aria-invalid="{{ $errors->has('contact') ? 'true' : 'false' }}">
                                    @error('contact')
                                        <p class="error" role="alert">{{ $message }}</p>
                                    @enderror
                                </div>
                            </fieldset>
                        @endif
                    @endforeach
                </div>
                @error('mode')
                    <p class="error" role="alert">{{ $message }}</p>
                @enderror
            </fieldset>
            <button class="button" type="submit">{{ __('filing.next') }}</button>
        </form>
        @unless ($signedIn)
            <p class="hint" data-mode="identified">{{ __('filing.how.mode.identified.sign_in') }} <a href="{{ route('citizen.sign-in') }}" data-filing="sign-in">{{ __('filing.how.sign_in_link') }}</a></p>
        @endunless
        <p><a href="{{ route('citizen.filing.where') }}">{{ __('filing.back') }}</a></p>
    </div>
</x-citizen.layout>
