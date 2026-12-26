<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Each case keeps the policy version it was registered under. Publishing a version takes a reason and a fresh authenticator code, and applies to cases registered from then on.') }}
    </p>

    {{-- The region default's targets, as the prototype's D05 (issue #1229). --}}
    <ul class="console-stats console-admin-tiles">
        @foreach ($this->targets() as $target)
            <li class="console-stat">
                <span class="console-stat-label">{{ __('Region default, :priority, version :version', ['priority' => $target['priority'], 'version' => $target['version']]) }}</span>
                <span class="console-admin-tile-value">{{ __('First response in :days working days', ['days' => $target['first_response']]) }}</span>
                <span class="console-admin-tile-value">{{ __('Resolution in :days days', ['days' => $target['resolution']]) }}</span>
            </li>
        @endforeach
    </ul>

    {{ $this->table }}

    <p class="text-sm console-admin-tile-note">
        {{ __('Working days are Monday to Friday, without the holidays on the holiday calendar; the first response and a paper acknowledgement count them. The resolution and the appeal count calendar days, weekends and holidays included. Days end at midnight in Addis Ababa.') }}
        <a class="underline" href="{{ \App\Filament\Admin\Pages\HolidayCalendarPage::getUrl() }}">{{ __('Holiday calendar') }}</a>
        ·
        <a class="underline" href="{{ \App\Filament\Admin\Pages\EscalationLaddersPage::getUrl() }}">{{ __('Escalation ladders') }}</a>
    </p>
</x-filament-panels::page>
