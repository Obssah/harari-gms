{{-- Screen A31: the citizen site's error pages (issue #894; Q262), in the citizen's language and the site's frame. What happened and what to do next; never a message, class, file or stack (Q218). A raised card on the band with the next steps as tiles (design refresh, issue #998). --}}
@php($title = $kind === '429' ? __('site.busy.title') : __('site.error.'.$kind.'.title'))
<x-citizen.layout :title="$title" :band="true">
    <div class="wrap narrow error-card">
        <span class="card-icon card-icon-warn"><x-citizen.icon :name="$kind === '429' ? 'clock' : 'alert'" /></span>
        <h1>{{ $title }}</h1>
        <p class="notice notice-warn" role="alert" data-error="{{ $kind }}"@if ($kind === '429') data-site="busy"@endif>{{ $kind === '429' ? __('site.busy.text') : __('site.error.'.$kind.'.text') }}</p>
        <x-citizen.kept-words :texts="$kept" />
        <p class="hint error-code" data-error="code">{{ __('site.error.code', ['status' => $status]) }}</p>
        <h2 class="error-next-title">{{ __('site.error.next') }}</h2>
        <ul class="hand-tiles hand-tiles-two error-next">
            <li><span class="hand-icon"><x-citizen.icon name="home" /></span><a href="{{ route('citizen.home') }}">{{ __('site.home') }}</a></li>
            @if (in_array($kind, ['403', '404', '419'], true))
                <li><span class="hand-icon"><x-citizen.icon name="track" /></span><a href="{{ route('citizen.track') }}" data-error="track">{{ __('site.error.track') }}</a></li>
            @endif
        </ul>
        <p class="hint auth-strip"><span class="auth-strip-icon"><x-citizen.icon name="phone" /></span><span>{{ __('site.error.hint') }} <a href="{{ route('citizen.emergency') }}">{{ __('site.emergency_link') }}</a></span></p>
    </div>
</x-citizen.layout>
