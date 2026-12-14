{{-- Screen A05: on the way to the Fayda site (issue #888; Q259). A plain link: forms on this site send only to this site. --}}
<x-citizen.layout :title="__('account.fayda.title')">
    <div class="wrap narrow">
        <h1>{{ __('account.fayda.title') }}</h1>
        <p>{{ __('account.fayda.leaving') }}</p>
        <p class="hint">{{ __('account.fayda.leaving_hint') }}</p>
        <p><a class="button" href="{{ $url }}" rel="noreferrer" data-account="fayda-go">{{ __('account.fayda.go') }}</a></p>
        <p><a href="{{ route('citizen.sign-in') }}">{{ __('account.fayda.back') }}</a></p>
    </div>
</x-citizen.layout>
