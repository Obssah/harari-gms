{{-- Screen A13: check the answers, each with a link back to its step (issues #862, #864, #866; Q246-Q248). Nothing is sent here: the PIN, the agreement and the send button are the next and last step (ADR-0042; audit F5). --}}
<x-citizen.layout :title="__('filing.step.check')" :band="true">
    <div class="wrap narrow">
        <x-citizen.steps current="review" />
        <h1>{{ __('filing.step.check') }}</h1>
        <p>{{ __('filing.review.lead') }}</p>
        <section class="summary" data-filing="summary">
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
            <div class="summary-part" data-summary="how">
                <h2>{{ __('filing.step.who') }}</h2>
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
                <p><a href="{{ route('citizen.filing.how') }}">{{ __('filing.review.change', ['step' => __('filing.step.who')]) }}</a></p>
            </div>
        </section>
        <p class="summary-next"><a class="button" href="{{ route('citizen.filing.pin') }}" data-filing="continue">{{ __('filing.check.continue') }}</a></p>
        <form method="post" action="{{ route('citizen.filing.done') }}">
            @csrf
            <button class="button button-quiet" type="submit" data-filing="cancel">{{ __('filing.review.cancel') }}</button>
        </form>
    </div>
</x-citizen.layout>
