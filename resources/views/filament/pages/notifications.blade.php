<x-filament-panels::page>
    @php($centre = $this->centre())

    <x-filament::section :heading="__('Items')" :description="__('Latest first, in Addis Ababa time. An item is marked new until you mark all as seen.')">
        @if ($centre['items'] === [])
            <p class="text-sm">{{ __('Nothing for you now.') }}</p>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="text-start">{{ __('What') }}</th>
                        <th class="text-start">{{ __('Case') }}</th>
                        <th class="text-start">{{ __('When') }}</th>
                        <th class="text-start"><span class="sr-only">{{ __('Seen') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($centre['items'] as $item)
                        <tr>
                            <td>
                                @if ($item['reference'] === null && $item['url'] !== null)
                                    <a class="underline" href="{{ $item['url'] }}">{{ $item['label'] }}</a>
                                @else
                                    {{ $item['label'] }}
                                @endif
                            </td>
                            <td>
                                @if ($item['reference'] !== null && $item['url'] !== null)
                                    <a class="underline" href="{{ $item['url'] }}">{{ $item['reference'] }}</a>
                                @else
                                    {{ $item['reference'] ?? '—' }}
                                @endif
                            </td>
                            <td>{{ $item['at'] }}</td>
                            <td>
                                @if ($item['unread'])
                                    <x-filament::badge color="primary">{{ __('New') }}</x-filament::badge>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    @if ($centre['alerts'] !== [])
        <x-filament::section :heading="__('System alerts')" :description="__('For your roles; they belong to no case.')">
            <ul class="text-sm">
                @foreach ($centre['alerts'] as $alert)
                    <li>
                        {{ $alert['at'] }}: {{ $alert['label'] }}
                        @if ($alert['unread'])
                            <x-filament::badge color="warning">{{ __('New') }}</x-filament::badge>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    <x-filament::section :heading="__('Alerts outside the staff site')">
        <p class="text-sm">{{ $this->alertChoice() }}</p>
    </x-filament::section>
</x-filament-panels::page>
