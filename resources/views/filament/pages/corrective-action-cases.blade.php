<div class="space-y-4 text-sm">
    <p class="whitespace-pre-line">{{ $details }}</p>
    @if ($outcome !== null)
        <p class="font-medium">{{ __('Outcome') }}</p>
        <p class="whitespace-pre-line">{{ $outcome }}</p>
    @endif
    <p class="font-medium">{{ __('Cases it answers') }}</p>
    @if ($cases === [])
        <p>{{ __('No case is linked yet.') }}</p>
    @else
        <ul class="space-y-2">
            @foreach ($cases as $case)
                <li>
                    <a href="{{ $case['url'] }}" class="font-mono underline">{{ $case['reference'] }}</a>
                    <span>· {{ $case['by'] }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</div>
