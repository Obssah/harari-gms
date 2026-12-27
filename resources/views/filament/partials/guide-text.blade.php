{{-- One guide sentence: every part escaped, the button names in bold (GuideText; issue #1248). --}}
@foreach (\App\Support\Guide\GuideText::parts($text) as $part)@if ($part['bold'])<strong>{{ $part['text'] }}</strong>@else{{ $part['text'] }}@endif@endforeach
