{{-- One guide sentence: every part escaped, the button names in bold (GuideText; issue #1248). Blade reads a directive only after a space or a sign, so @endforeach has a line of its own; PHP drops that line break. --}}
@foreach (\App\Support\Guide\GuideText::parts($text) as $part)@if ($part['bold'])<strong>{{ $part['text'] }}</strong>@else{{ $part['text'] }}@endif
@endforeach
