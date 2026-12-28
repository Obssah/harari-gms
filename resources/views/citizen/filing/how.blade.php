{{-- Screens A04 and A06: how to be known, and for whom (issue #862; Q246); under the account's name when signed in (issue #886; Q258). Nothing here is sent until the review. While an administrator has paused SMS, the copy goes by email only and the box asks for an email address (issue #1260). --}}
<x-citizen.layout :title="__('filing.how.title')" :band="true">
    <div class="wrap narrow">
        <x-citizen.steps current="how" />
        <h1>{{ __('filing.how.title') }}</h1>
        <p>{{ __('filing.how.lead') }}</p>
        @php
            $mode = old('mode', $draft['mode'] ?? null);
        @endphp
        <form class="form" method="post" action="{{ route('citizen.filing.how.save') }}">
            @csrf
            <fieldset class="field">
                <legend>{{ __('filing.how.mode') }}</legend>
                <div class="modes">
                    @foreach (\App\Http\Controllers\Citizen\FilingWizard::MODES as $option)
                        <label class="mode" data-mode="{{ $option }}">
                            <span class="tile" aria-hidden="true"><x-citizen.icon :name="$option === 'anonymous' ? 'mask' : 'lock'" /></span>
                            <span class="mode-pick"><input type="radio" name="mode" value="{{ $option }}" required @checked($mode === $option)> <b>{{ __('filing.how.mode.'.$option) }}</b></span>
                            <span class="hint">{{ __('filing.how.mode.'.$option.'.text') }}</span>
                        </label>
                    @endforeach
                    @if ($signedIn)
                        <label class="mode" data-mode="identified">
                            <span class="tile" aria-hidden="true"><x-citizen.icon name="person" /></span>
                            <span class="mode-pick"><input type="radio" name="mode" value="identified" required @checked($mode === 'identified')> <b>{{ __('filing.how.mode.identified') }}</b></span>
                            <span class="hint">{{ __('filing.how.mode.identified.signed_in') }}</span>
                        </label>
                    @elseif ($signInOffered)
                        <div class="mode mode-later" data-mode="identified">
                            <span class="tile" aria-hidden="true"><x-citizen.icon name="person" /></span>
                            <b>{{ __('filing.how.mode.identified') }}</b>
                            <span class="hint">{{ __('filing.how.mode.identified.sign_in') }}</span>
                            <a href="{{ route('citizen.sign-in') }}" data-filing="sign-in">{{ __('filing.how.sign_in_link') }}</a>
                        </div>
                    @endif
                </div>
                @error('mode')
                    <p class="error" role="alert">{{ $message }}</p>
                @enderror
            </fieldset>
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
                @php
                    $emailOnly = $contactChannels === ['email'];
                @endphp
                <fieldset class="field" data-filing="contact-channel">
                    <legend>{{ __('filing.how.contact_channel') }}</legend>
                    <p class="hint">{{ __($emailOnly ? 'filing.how.contact_hint_email' : 'filing.how.contact_hint') }}</p>
                    @if ($emailOnly)
                        <input type="hidden" name="contact_channel" value="email">
                    @else
                        @php
                            $channel = old('contact_channel', $draft['contact_channel'] ?? $contactChannels[0]);
                        @endphp
                        <div class="options">
                            @foreach ($contactChannels as $option)
                                <label class="option"><input type="radio" name="contact_channel" value="{{ $option }}" @checked($channel === $option)> {{ __('filing.how.contact.'.$option) }}</label>
                            @endforeach
                        </div>
                    @endif
                </fieldset>
                <div class="field">
                    <label for="contact">{{ __($emailOnly ? 'filing.how.contact_email' : 'filing.how.contact') }}</label>
                    <input id="contact" name="contact" type="{{ $emailOnly ? 'email' : 'text' }}" maxlength="254" autocomplete="off" inputmode="email" value="{{ old('contact', $draft['contact'] ?? '') }}" aria-invalid="{{ $errors->has('contact') ? 'true' : 'false' }}">
                    @error('contact')
                        <p class="error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
            </fieldset>
            <button class="button" type="submit">{{ __('filing.next') }}</button>
        </form>
        <p><a href="{{ route('citizen.file') }}">{{ __('filing.back_to_ways') }}</a></p>
    </div>
</x-citizen.layout>
