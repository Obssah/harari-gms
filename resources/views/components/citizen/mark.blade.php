{{-- The regional emblem (ADR-0045): a vector redraw of the picture the client supplied, served from this site. The name stands beside it in text, so the picture says nothing to a screen reader. On a white disc, so its black lines show on any background. --}}
<img {{ $attributes->merge(['class' => 'mark']) }} src="{{ \App\Support\Assets::url('img/emblem.svg') }}" width="40" height="40" alt="">
