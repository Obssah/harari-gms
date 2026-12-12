<x-filament-panels::page>
    <p class="text-sm">
        {{ __('What became of the AI suggestions, per capability and language. The acceptance rate is the accepted suggestions over those accepted or rejected; a suggestion nobody answered on a closed or 14-day-old case counts as ignored. No case appears here. Machine Harari is never suggested, so Harari has no translation or transcription row.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
