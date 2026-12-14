{{-- Screen A31: the citizen site's error pages (issue #894; Q262), in the citizen's language and the site's frame. What happened and what to do next; never a message, class, file or stack (Q218). --}}
@php($title = $kind === '429' ? __('site.busy.title') : __('site.error.'.$kind.'.title'))
<x-citizen.layout :title="$title">
    <div class="wrap narrow">
        <h1>{{ $title }}</h1>
        <p class="notice notice-warn" role="alert" data-error="{{ $kind }}"@if ($kind === '429') data-site="busy"@endif>{{ $kind === '429' ? __('site.busy.text') : __('site.error.'.$kind.'.text') }}</p>
        <x-citizen.kept-words :texts="$kept" />
        <p class="hint" data-error="code">{{ __('site.error.code', ['status' => $status]) }}</p>
        <ul class="error-next">
            <li><a href="{{ route('citizen.home') }}">{{ __('site.home') }}</a></li>
            @if (in_array($kind, ['403', '404', '419'], true))
                <li><a href="{{ route('citizen.track') }}" data-error="track">{{ __('site.error.track') }}</a></li>
            @endif
        </ul>
        <p class="hint">{{ __('site.error.hint') }} <a href="{{ route('citizen.emergency') }}">{{ __('site.emergency_link') }}</a></p>
    </div>
</x-citizen.layout>
