<x-filament-panels::page>
    <p class="text-sm">
        {{ __('These are the texts sent outside the system: the SMS and email notices, the sign-in code, the staff alert and the letter paragraphs. A text in force is the approved one, else the language file; a language without either falls back to the next one. Each draft is checked against the notice rules, and a different language reviewer approves it.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
