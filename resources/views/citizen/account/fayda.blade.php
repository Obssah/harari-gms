{{-- Screen A05: on the way to the Fayda site (issue #888; Q259). A plain link: forms on this site send only to this site. A raised card on the band (design refresh, issue #996). --}}
<x-citizen.layout :title="__('account.fayda.title')" :band="true">
    <div class="wrap narrow auth-card">
        <span class="card-art card-art-teal"><x-citizen.spot name="account" /></span>
        <h1>{{ __('account.fayda.title') }}</h1>
        <p>{{ __('account.fayda.leaving') }}</p>
        <p class="hint auth-strip"><span class="auth-strip-icon"><x-citizen.icon name="lock" /></span><span>{{ __('account.fayda.leaving_hint') }}</span></p>
        <p><a class="button" href="{{ $url }}" rel="noreferrer" data-account="fayda-go">{{ __('account.fayda.go') }}</a></p>
        <p class="auth-again"><a href="{{ route('citizen.sign-in') }}">{{ __('account.fayda.back') }}</a></p>
    </div>
</x-citizen.layout>
