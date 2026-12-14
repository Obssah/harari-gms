{{-- Screen A15: the receipt, shown once in this session for 30 minutes (issue #862; Q246). --}}
<x-citizen.layout :title="__('filing.receipt.title')">
    <div class="wrap narrow">
        <h1>{{ __('filing.receipt.title') }}</h1>
        <p class="notice notice-warn" data-filing="save">{{ __('filing.receipt.save') }}</p>
        <dl class="facts receipt" data-filing="receipt">
            <dt>{{ __('filing.receipt.code') }}</dt>
            <dd><code class="receipt-code" translate="no">{{ $filed['receipt'] }}</code></dd>
            <dt>{{ __('filing.receipt.tag') }}</dt>
            <dd><code translate="no">{{ $filed['notice_tag'] }}</code></dd>
            <dt>{{ __('filing.receipt.reference') }}</dt>
            <dd translate="no">{{ $filed['reference'] }}</dd>
        </dl>
        <p class="hint">{{ __('filing.receipt.tag_hint') }}</p>
        <p class="hint">{{ __('filing.receipt.pin_hint') }}</p>
        <form class="receipt-pdf" method="post" action="{{ route('citizen.filing.sheet') }}">
            @csrf
            <button class="button" type="submit">{{ __('filing.receipt.pdf') }}</button>
        </form>
        <h2>{{ __('filing.receipt.next') }}</h2>
        <p>{{ __('filing.receipt.next_text') }}</p>
        <ul class="page-list-plain">
            <li><a href="{{ route('citizen.track.case') }}">{{ __('filing.receipt.see') }}</a></li>
            <li><a href="{{ route('citizen.track.case') }}" data-filing="add-files">{{ __('filing.receipt.files') }}</a></li>
        </ul>
        <form method="post" action="{{ route('citizen.filing.done') }}">
            @csrf
            <button class="button button-quiet" type="submit" data-filing="done">{{ __('filing.receipt.done') }}</button>
        </form>
    </div>
</x-citizen.layout>
