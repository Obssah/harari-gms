{{-- A citizen page refused by a backstop limit (issue #848; Q239): try again in a minute. --}}
<x-citizen.layout :title="__('site.busy.title')">
    <div class="wrap narrow">
        <h1>{{ __('site.busy.title') }}</h1>
        <p class="notice notice-warn" role="alert" data-site="busy">{{ __('site.busy.text') }}</p>
        <p><a href="{{ route('citizen.home') }}">{{ __('site.home') }}</a></p>
    </div>
</x-citizen.layout>
