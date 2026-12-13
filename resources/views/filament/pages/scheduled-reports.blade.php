<x-filament-panels::page>
    <p class="text-sm">
        {{ __('A scheduled report gives the office scorecards of the month before, counts only, made early each month in one language as PDF, DOCX or both. It goes to you and the staff you add, who must be able to read that office or region themselves. Changes to a schedule are recorded in the audit log.') }}
    </p>

    <x-filament::section :heading="__('Your schedules')">
        @php($schedules = $this->schedules())
        @if ($schedules === [])
            <p class="text-sm">{{ __('You have not scheduled a report.') }}</p>
        @else
            <ul class="space-y-3 text-sm">
                @foreach ($schedules as $schedule)
                    <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <p class="font-medium">{{ __(':scope, in :language, as :formats', ['scope' => $schedule['scope'], 'language' => $schedule['language'], 'formats' => $schedule['formats']]) }}</p>
                        <p>{{ $schedule['recipients'] }}</p>
                        <p>{{ $schedule['stopped'] === null ? __('Since :at', ['at' => $schedule['since']]) : __('Since :at; stopped :stopped', ['at' => $schedule['since'], 'stopped' => $schedule['stopped']]) }}</p>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
