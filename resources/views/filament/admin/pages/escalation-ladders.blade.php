@php($ladder = $this->ladder())
<x-filament-panels::page>
    <p class="text-sm">
        {{ __('What raises a case up the ladder, and who is alerted at each level. Escalation raises the case\'s level, alerts that person and shows the case in their escalation queue; it never changes the state or the deadline. The level only goes up, until the case leaves the breach. Who is alerted and the order of the triggers are fixed; the numbers are part of each SLA policy version.') }}
    </p>

    <x-filament::section :heading="__('Default ladder')" :description="$ladder === null ? null : __('The region default, standard priority, version :version.', ['version' => $ladder['version']])">
        <x-slot name="afterHeader">
            <x-filament::link :href="\App\Filament\Admin\Pages\SlaPoliciesPage::getUrl()" icon="heroicon-m-arrow-right" icon-position="after">{{ __('Change the numbers on SLA policies') }}</x-filament::link>
        </x-slot>
        @if ($ladder === null)
            <p class="text-sm">{{ __('No region default policy is in force.') }}</p>
        @else
            <ol class="console-ladder">
                @foreach ($ladder['levels'] as $level)
                    <li class="console-ladder-step">
                        <span class="console-ladder-level">{{ $level['level'] }}</span>
                        <span class="console-ladder-who">{{ $level['who'] }}</span>
                        <ul class="console-ladder-when">
                            @foreach ($level['when'] as $when)
                                <li>{{ $when }}</li>
                            @endforeach
                        </ul>
                    </li>
                @endforeach
            </ol>
        @endif
        <ul class="console-ladder-notes text-sm">
            <li>{{ __('An excluded person is skipped: the alert goes to the next level up, and the skip is audited.') }}</li>
            <li>{{ __('A case about a senior official climbs inside the independent queue: the queue handler, the queue supervisor, then the Grievance Office head.') }}</li>
            <li>{{ __('An unassigned or triage case goes to the triage supervisor at L1 and the Grievance Office head at L2.') }}</li>
            <li>{{ __('The alert shows in the staff site, and by SMS or email when the person chose it. The citizen never sees the level or who was alerted.') }}</li>
        </ul>
    </x-filament::section>

    <x-filament::section :heading="__('Every policy in force')" :description="__('The numbers each policy\'s cases climb at. A case climbs by the version its resolution clock runs on, so a new version never changes a running clock.')">
        <div class="console-dp-wrap">
            <table class="w-full text-sm console-dp-table">
                <thead>
                    <tr>
                        <th class="text-start" scope="col">{{ __('Covers') }}</th>
                        <th class="text-start" scope="col">{{ __('Priority') }}</th>
                        <th class="text-start" scope="col">{{ __('Version') }}</th>
                        @foreach (\App\Filament\Admin\Pages\EscalationLaddersPage::columns() as $heading)
                            <th class="text-end" scope="col">{{ $heading }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->rows() as $row)
                        <tr>
                            <td class="font-mono">{{ $row['covers'] }}</td>
                            <td>{{ $row['priority'] }}</td>
                            <td>{{ $row['version'] }}</td>
                            @foreach (array_keys(\App\Filament\Admin\Pages\EscalationLaddersPage::columns()) as $key)
                                <td class="text-end console-root-causes-count">{{ $row['numbers'][$key] ?? '—' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
