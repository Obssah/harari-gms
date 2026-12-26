<x-filament-panels::page>
    <p class="text-sm">
        {{ __('A scheduled report gives the office scorecards of the month before, counts only, made early each month in one language as PDF, DOCX or both. It goes to you and the staff you add, who must be able to read that office or region themselves. Changes to a schedule are recorded in the audit log.') }}
    </p>

    <x-filament::section :heading="__('Your schedules')">
        @php($schedules = $this->schedules())
        @if ($schedules === [])
            <p class="text-sm">{{ __('You have not scheduled a report.') }}</p>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="text-start" scope="col">{{ __('Report') }}</th>
                        <th class="text-start" scope="col">{{ __('Schedule') }}</th>
                        <th class="text-start" scope="col">{{ __('Language') }}</th>
                        <th class="text-start" scope="col">{{ __('Format') }}</th>
                        <th class="text-start" scope="col">{{ __('Sent to') }}</th>
                        <th class="text-start" scope="col">{{ __('Last run') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($schedules as $schedule)
                        <tr>
                            <td>{{ __('Office scorecards: :scope', ['scope' => $schedule['scope']]) }}</td>
                            <td>
                                @if ($schedule['stopped'] === null)
                                    {{ __('Early each month, for the month before') }}
                                @endif
                                <span class="console-report-since">{{ $schedule['stopped'] === null ? __('Since :at', ['at' => $schedule['since']]) : __('Since :at; stopped :stopped', ['at' => $schedule['since'], 'stopped' => $schedule['stopped']]) }}</span>
                            </td>
                            <td>{{ $schedule['language'] }}</td>
                            <td>{{ $schedule['formats'] }}</td>
                            <td>{{ $schedule['recipients'] }}</td>
                            <td>{{ $this->lastRun($schedule['id']) ?? __('Not yet') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
