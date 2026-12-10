{{-- Ported from obssa/harari-ita-portal@9b1af658d063ceaf1f88be4afb55c678c845eb97:resources/views/components/locale-meta.blade.php. Changes: none (port-list.md part 2). --}}
<link rel="canonical" href="{{ $canonical }}">
@foreach ($urls as $locale => $url)
    <link rel="alternate" hreflang="{{ $locale }}" href="{{ $url }}">
@endforeach
@if ($default)
    <link rel="alternate" hreflang="x-default" href="{{ $default }}">
@endif
