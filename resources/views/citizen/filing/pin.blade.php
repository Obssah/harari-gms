{{-- Screen A14, the last step (ADR-0042; audit F5): choose a PIN, agree and send. It comes after the check, so the PIN is typed and sent at once and is never kept between pages or put back into the form. --}}
<x-citizen.layout :title="__('filing.send.title')" :band="true">
    <div class="wrap narrow">
        <x-citizen.steps current="send" />
        <h1>{{ __('filing.send.title') }}</h1>
        <p>{{ __('filing.review.pin_lead') }}</p>
        @if ($errors->any())
            <div class="notice notice-danger" role="alert" data-filing="error">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif
        <form class="form" method="post" action="{{ route('citizen.filing.send') }}" @if ($checkNeeded) data-proof-of-work="{{ url('api/v1/challenge') }}" @endif>
            @csrf
            {{-- The same form sent twice files once (A14; Q270). --}}
            <input type="hidden" name="send_key" value="{{ $sendKey }}">
            <div class="field">
                <label for="pin">{{ __('filing.review.pin') }}</label>
                <p class="hint" id="pin-hint">{{ __('filing.review.pin_hint', ['min' => \App\Domain\Intake\ReceiptPin::MIN, 'max' => \App\Domain\Intake\ReceiptPin::MAX]) }}</p>
                <input id="pin" name="pin" type="password" required minlength="{{ \App\Domain\Intake\ReceiptPin::MIN }}" maxlength="{{ \App\Domain\Intake\ReceiptPin::MAX }}" autocomplete="new-password" aria-describedby="pin-hint" aria-invalid="{{ $errors->has('pin') ? 'true' : 'false' }}">
            </div>
            <div class="field">
                <label for="pin_confirmation">{{ __('filing.review.pin_again') }}</label>
                <input id="pin_confirmation" name="pin_confirmation" type="password" required minlength="{{ \App\Domain\Intake\ReceiptPin::MIN }}" maxlength="{{ \App\Domain\Intake\ReceiptPin::MAX }}" autocomplete="new-password">
            </div>
            <h2>{{ __('filing.review.privacy_title') }}</h2>
            <p>{{ __('filing.review.privacy') }} <a href="{{ route('citizen.page', ['page' => 'privacy']) }}">{{ __('site.privacy_link') }}</a></p>
            <label class="option option-wide"><input type="checkbox" name="consent" value="1" required aria-invalid="{{ $errors->has('consent') ? 'true' : 'false' }}"> {{ __('filing.review.consent') }}</label>
            @if ($checkNeeded)
                <input type="hidden" name="altcha" value="">
            @endif
            <button class="button" type="submit" data-checking="{{ __('track.checking') }}">{{ __('filing.review.send') }}</button>
        </form>
        @if ($checkNeeded)
            <script src="{{ \App\Support\Assets::url('js/proof-of-work.js') }}" nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" defer></script>
        @endif
        <p><a href="{{ route('citizen.filing.review') }}">{{ __('filing.back') }}</a></p>
    </div>
</x-citizen.layout>
