@if ($translations !== [])
    <ul class="mt-2 space-y-2 border-s-2 border-gray-200 ps-3 dark:border-white/10">
        @foreach ($translations as $translation)
            <li>
                <p class="font-medium">{{ __('Into :language', ['language' => $translation['language']]) }} · <span class="text-gray-500 dark:text-gray-400">{{ $translation['state'] }}</span></p>
                @if ($translation['text'] !== null)
                    <p class="whitespace-pre-line">{{ $translation['text'] }}</p>
                @endif
            </li>
        @endforeach
    </ul>
@endif
