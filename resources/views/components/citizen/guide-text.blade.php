@props(['text', 'values' => []])
{{-- One sentence of the citizen guide (issue #1249): every part escaped, in bold where it is bold, and a button's name (a placeholder's value) marked as a key, in the reader's language (GuideText). @endforeach has a line of its own, as Blade reads no directive straight after a word; PHP drops the line break. --}}
@foreach (\App\Support\Guide\GuideText::parts($text, $values) as $part)@if ($part['bold'] && in_array($part['text'], $values, true))<strong class="guide-key">{{ $part['text'] }}</strong>@elseif ($part['bold'])<strong>{{ $part['text'] }}</strong>@else{{ $part['text'] }}@endif
@endforeach
