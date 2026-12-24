{{-- Screens A16 and A16b: open a grievance with its receipt code and PIN (issue #846; Q238), with a link to sign in for a grievance filed with a phone number (A05; issue #884). Neither is ever put back into the form. --}}
@inject('citizenChannels', 'App\Actions\Citizen\CitizenChannels')
<x-citizen.layout :title="__('track.title')" :band="true">
    <div class="wrap narrow">
        <span class="card-art"><x-citizen.spot name="follow" /></span>
        <h1>{{ __('track.title') }}</h1>
        <p>{{ __('track.lead') }}</p>
        @if ($citizenChannels->signInOffered())
            <p class="hint" data-track="sign-in">{{ __('track.sign_in_hint') }} <a href="{{ route('citizen.sign-in') }}">{{ __('track.sign_in_link') }}</a></p>
        @endif
        @if ($errors->any())
            <div @class(['notice', 'notice-danger' => ! session('citizen_track_locked'), 'notice-warn' => session('citizen_track_locked')]) role="alert" data-track="error">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif
        <form class="form" method="post" action="{{ route('citizen.track.open') }}" @if ($checkNeeded) data-proof-of-work="{{ url('api/v1/challenge') }}" @endif>
            @csrf
            <div class="field">
                <label for="receipt">{{ __('track.receipt') }}</label>
                <p class="hint" id="receipt-hint">{{ __('track.receipt_hint') }}</p>
                <input id="receipt" name="receipt" type="text" required minlength="17" maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="receipt-hint" @error('receipt') aria-invalid="true" @enderror>
            </div>
            <div class="field">
                <label for="pin">{{ __('track.pin') }}</label>
                <p class="hint" id="pin-hint" data-track="never-asked">{{ __('receipt_sheet.never') }}</p>
                <input id="pin" name="pin" type="password" required maxlength="{{ \App\Domain\Intake\ReceiptPin::MAX }}" inputmode="numeric" autocomplete="off" aria-describedby="pin-hint" @error('pin') aria-invalid="true" @enderror>
            </div>
            @if ($checkNeeded)
                <input type="hidden" name="altcha" value="">
            @endif
            <button class="button" type="submit" data-checking="{{ __('track.checking') }}">{{ __('track.open') }}</button>
        </form>
        @if ($checkNeeded)
            <script src="{{ \App\Support\Assets::url('js/proof-of-work.js') }}" nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" defer></script>
        @endif
        <div class="track-lost">
            <span class="track-lost-icon"><x-citizen.icon name="key" /></span>
            <div>
                <h2>{{ __('track.lost') }}</h2>
                <p>{{ __('track.lost_text') }}</p>
            </div>
        </div>
    </div>
</x-citizen.layout>
