{{-- Beside the account forms (issue #1137; ADR-0045): the top of a gate of Harar Jugol under the site's teal, the regional emblem, the office's name and three of the site's promises. It comes after the form in the page, so a screen reader meets the form first; the stylesheet stands it at the card's side, or lays it as a banner along the card's top on a phone. --}}
@php($photo = \App\Support\Photos::ALL['gate-tall'])
<div class="auth-side" data-account="side">
    <x-citizen.photo class="auth-photo" name="gate-tall" :alt="__('photo.gate_tall')" sizes="(max-width: 60rem) 100vw, 25rem" :lazy="false" />
    <div class="auth-side-body">
        <p class="auth-side-brand"><x-citizen.mark class="auth-mark" /> <span><span class="auth-side-region">{{ __('brand.region') }}</span> <b>{{ __('brand.office') }}</b></span></p>
        <p class="auth-side-line">{{ __('home.headline') }} <span class="hero-mark">{{ __('home.headline_mark') }}</span></p>
        <ul class="auth-side-points">
            <li><x-citizen.icon name="lock" /> <span>{{ __('home.trust.ethiopia') }}</span></li>
            <li><x-citizen.icon name="eye-off" /> <span>{{ __('home.trust.no_trackers') }}</span></li>
            <li><x-citizen.icon name="clock" /> <span>{{ __('home.promise.on_time') }}</span></li>
        </ul>
    </div>
    <p class="auth-side-credit">{{ __('credits.by', ['author' => $photo['author']]) }}, {{ $photo['licence'] }} · <a href="{{ route('citizen.credits') }}">{{ __('credits.title') }}</a></p>
</div>
