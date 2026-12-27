{{-- One guide sentence: every part escaped, the button names in bold (GuideText; issues #1248, #1249). Blade reads a directive only after a space or a sign, so @endforeach has a line of its own; PHP drops that line break. --}}
@foreach (\App\Support\Guide\GuideText::parts($text, $values ?? []) as $part)@if ($part['bold'])<strong>{{ $part['text'] }}</strong>@else{{ $part['text'] }}@endif
@endforeach
