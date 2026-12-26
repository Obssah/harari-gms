<x-filament-panels::page>
    @php($work = $this->work())

    <x-filament::section :heading="__('Queues')">
        @if ($work['queues'] === [])
            <p class="text-sm">{{ __('No queue tab is yours.') }}</p>
        @else
            {{-- Each queue as a tile (issue #1004): the number large, the name under it; a screen reader hears the sentence. --}}
            <ul class="console-stats">
                @foreach ($work['queues'] as $queue)
                    <li @class([
                        'console-stat',
                        'console-stat-alert' => $queue['count'] > 0 && in_array($queue['key'], ['at_risk_or_breached', 'escalated_to_me', 'on_hold_review_due'], true),
                        'console-stat-busy' => $queue['count'] > 0,
                    ])>
                        <span class="console-stat-count" aria-hidden="true">{{ $queue['count'] }}</span>
                        <span class="console-stat-label" aria-hidden="true">{{ $queue['label'] }}</span>
                        <span class="sr-only">{{ __(':queue: :count', ['queue' => $queue['label'], 'count' => $queue['count']]) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    <x-filament::section :heading="__('Interim replies due')" :description="__('A resolution deadline at risk or passed, with no interim reply to the citizen yet.')">
        @if ($work['interim'] === [])
            <p class="text-sm">{{ __('No interim reply is due.') }}</p>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="text-start">{{ __('Case') }}</th>
                        <th class="text-start">{{ __('Due') }}</th>
                        <th class="text-start">{{ __('Health') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($work['interim'] as $row)
                        <tr>
                            <td><a class="underline" href="{{ $row['url'] }}">{{ $row['reference'] }}</a></td>
                            <td>{{ $row['due'] }}</td>
                            <td>{{ $row['health'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-filament::section :heading="__('My deadlines')" :description="__('The running deadlines of the cases you accepted, soonest first, in Addis Ababa time and both calendars.')">
        @if ($work['clocks'] === [])
            <p class="text-sm">{{ __('No deadline is running on your cases.') }}</p>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="text-start">{{ __('Case') }}</th>
                        <th class="text-start">{{ __('Category') }}</th>
                        <th class="text-start">{{ __('State') }}</th>
                        <th class="text-start">{{ __('Deadline') }}</th>
                        <th class="text-start">{{ __('Due') }}</th>
                        <th class="text-start">{{ __('Used') }}</th>
                        <th class="text-start">{{ __('Health') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($work['clocks'] as $row)
                        <tr>
                            <td><a class="underline" href="{{ $row['url'] }}">{{ $row['reference'] }}</a></td>
                            <td>{{ $row['category'] }}</td>
                            <td>{{ $row['state'] }}</td>
                            <td>{{ $row['clock'] }}</td>
                            <td>{{ $row['due'] }}</td>
                            <td>{{ $row['used'] }}</td>
                            <td>
                                <x-filament::badge :color="match ($row['health_key']) { 'breached' => 'danger', 'at_risk' => 'warning', default => 'success' }">
                                    {{ $row['health'] }}
                                </x-filament::badge>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-filament::section :heading="__('Escalated to me')">
        @if ($work['escalations'] === [])
            <p class="text-sm">{{ __('Nothing is escalated to you.') }}</p>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="text-start">{{ __('Case') }}</th>
                        <th class="text-start">{{ __('State') }}</th>
                        <th class="text-start">{{ __('Level') }}</th>
                        <th class="text-start">{{ __('In this state since') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($work['escalations'] as $row)
                        <tr>
                            <td><a class="underline" href="{{ $row['url'] }}">{{ $row['reference'] }}</a></td>
                            <td>{{ $row['state'] }}</td>
                            <td>{{ $row['level'] }}</td>
                            <td>{{ $row['since'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-panels::page>
