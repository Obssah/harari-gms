@props(['name', 'alt' => '', 'sizes' => '100vw', 'lazy' => true])
{{-- One of the site's own photographs of Harar (ADR-0045; issue #1131): WebP with a JPEG for browsers without it, both from this site, with the picture's size given so the page does not jump while it loads. --}}
@php($photo = \App\Support\Photos::ALL[$name])
<picture {{ $attributes->merge(['class' => 'photo']) }}>
    <source type="image/webp" srcset="{{ \App\Support\Photos::srcset($name, 'webp') }}" sizes="{{ $sizes }}">
    <img src="{{ \App\Support\Photos::url($name, $photo['width'], 'jpg') }}" srcset="{{ \App\Support\Photos::srcset($name, 'jpg') }}" sizes="{{ $sizes }}" width="{{ $photo['width'] }}" height="{{ $photo['height'] }}" alt="{{ $alt }}" decoding="async"@if ($lazy) loading="lazy"@else fetchpriority="high"@endif>
</picture>
