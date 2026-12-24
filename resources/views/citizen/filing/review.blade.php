{{-- Screens A13 and A14: check, agree, choose a PIN and send (issues #862, #864, #866; Q246-Q248). The PIN is never put back into the form. --}}
<x-citizen.layout :title="__('filing.review.title')" :band="true">
    <div class="wrap narrow">
        <x-citizen.steps current="review" />
        <h1>{{ __('filing.review.title') }}</h1>
        <p>{{ __('filing.review.lead') }}</p>
        <section class="summary" data-filing="summary">
            <div class="summary-part" data-summary="how">
                <h2>{{ __('filing.step.how') }}</h2>
                <dl class="facts">
                    <dt>{{ __('filing.how.mode') }}</dt>
                    <dd>{{ __('filing.how.mode.'.$draft['mode']) }}</dd>
                    @if ($draft['mode'] === 'confidential')
                        <dt>{{ __('filing.how.name') }}</dt>
                        <dd>{{ $draft['name'] }}</dd>
                        @if (($draft['represented'] ?? null) !== null)
                            <dt>{{ __('filing.how.represented') }}</dt>
                            <dd>{{ $draft['represented'] }}</dd>
                        @endif
                        <dt>{{ __('filing.how.contact') }}</dt>
                        <dd>{{ ($draft['contact'] ?? null) === null ? __('filing.review.no_contact') : __('filing.how.contact.'.$draft['contact_channel']).': '.$draft['contact'] }}</dd>
                    @endif
                </dl>
                <p><a href="{{ route('citizen.filing.how') }}">{{ __('filing.review.change', ['step' => __('filing.step.how')]) }}</a></p>
            </div>
            <div class="summary-part" data-summary="what">
                <h2>{{ __('filing.step.what') }}</h2>
                <p class="summary-text" lang="{{ $draft['description_language'] === 'und' ? app()->getLocale() : $draft['description_language'] }}">{{ $draft['description'] }}</p>
                <dl class="facts">
                    <dt>{{ __('filing.what.language') }}</dt>
                    <dd>{{ __('filing.language.'.$draft['description_language']) }}</dd>
                    <dt>{{ __('filing.what.urgent') }}</dt>
                    <dd>{{ ($draft['is_urgent'] ?? false) ? __('filing.review.yes') : __('filing.review.no') }}</dd>
                </dl>
                <p><a href="{{ route('citizen.filing.what') }}">{{ __('filing.review.change', ['step' => __('filing.step.what')]) }}</a></p>
            </div>
            <div class="summary-part" data-summary="kind">
                <h2>{{ __('filing.step.kind') }}</h2>
                <dl class="facts">
                    <dt>{{ __('filing.kind.category') }}</dt>
                    @if ($category === null)
                        <dd>{{ __('filing.kind.none_review') }}</dd>
                    @else
                        <dd lang="{{ $category['lang'] }}">{{ $category['name'] }}</dd>
                    @endif
                    @foreach ($answers as $answer)
                        <dt lang="{{ $answer['label_lang'] }}">{{ $answer['label'] }}</dt>
                        <dd lang="{{ $answer['value_lang'] ?? app()->getLocale() }}">{{ $answer['value'] }}</dd>
                    @endforeach
                </dl>
                <p><a href="{{ route('citizen.filing.kind') }}">{{ __('filing.review.change', ['step' => __('filing.step.kind')]) }}</a></p>
                @if (($draft['version_id'] ?? null) !== null)
                    <p><a href="{{ route('citizen.filing.questions') }}">{{ __('filing.questions.change') }}</a></p>
                @endif
            </div>
            <div class="summary-part" data-summary="where">
                <h2>{{ __('filing.step.where') }}</h2>
                <dl class="facts">
                    <dt>{{ __('filing.where.place') }}</dt>
                    @if ($place === null)
                        <dd>{{ __('filing.review.not_given') }}</dd>
                    @else
                        <dd lang="{{ $place['lang'] }}">{{ $place['name'] }}</dd>
                    @endif
                    <dt>{{ __('filing.where.date') }}</dt>
                    <dd>{{ $day ?? __('filing.review.not_given') }}</dd>
                    <dt>{{ __('filing.who.office') }}</dt>
                    @if ($office === null)
                        <dd data-filing="review-office">{{ __('filing.review.not_given') }}</dd>
                    @else
                        <dd lang="{{ $office['lang'] }}" data-filing="review-office">{{ $office['name'] }}</dd>
                        <dt>{{ __('filing.official.label') }}</dt>
                        @if ($official !== null)
                            <dd data-filing="review-official">{{ $official['name'] }}, <span lang="{{ $official['title_lang'] }}">{{ $official['title'] }}</span></dd>
                        @else
                            <dd data-filing="review-official">{{ __('filing.official.not_known') }}</dd>
                            @if (($draft['party_hint'] ?? null) !== null)
                                <dt>{{ __('filing.official.hint') }}</dt>
                                <dd data-filing="review-hint">{{ $draft['party_hint'] }}</dd>
                            @endif
                        @endif
                    @endif
                </dl>
                <p><a href="{{ route('citizen.filing.where') }}">{{ __('filing.review.change', ['step' => __('filing.step.where')]) }}</a></p>
                @if (($draft['party_office_id'] ?? null) !== null)
                    <p><a href="{{ route('citizen.filing.official') }}">{{ __('filing.official.change') }}</a></p>
                @endif
            </div>
        </section>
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
            <h2>{{ __('filing.review.pin_title') }}</h2>
            <p>{{ __('filing.review.pin_lead') }}</p>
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
        <form method="post" action="{{ route('citizen.filing.done') }}">
            @csrf
            <button class="button button-quiet" type="submit" data-filing="cancel">{{ __('filing.review.cancel') }}</button>
        </form>
    </div>
</x-citizen.layout>
