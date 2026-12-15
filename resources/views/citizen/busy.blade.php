{{-- A citizen page refused by a backstop limit (issue #848; Q239): try again in a minute. A raised card on the band (design refresh, issue #998). --}}
<x-citizen.layout :title="__('site.busy.title')" :band="true">
    <div class="wrap narrow error-card">
        <span class="card-icon card-icon-warn"><x-citizen.icon name="clock" /></span>
        <h1>{{ __('site.busy.title') }}</h1>
        <p class="notice notice-warn" role="alert" data-site="busy">{{ __('site.busy.text') }}</p>
        <p class="error-home"><a class="button" href="{{ route('citizen.home') }}"><x-citizen.icon name="home" />{{ __('site.home') }}</a></p>
    </div>
</x-citizen.layout>
