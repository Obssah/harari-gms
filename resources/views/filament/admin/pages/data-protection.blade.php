@php($overview = $this->overview())
@php($deletion = $overview['deletion'])
<x-filament-panels::page>
    <p class="text-sm">
        {{ __('The four data protection registers on one page: data-subject requests, legal holds, deletion certificates and the breach register. Each tab lists its register as its own page shows it; the actions are on that page. Times are in Addis Ababa.') }}
    </p>

    {{-- The last deletion run, as the prototype's C21 has it (issue #1222). --}}
    <x-filament::section :heading="__('Last deletion run')">
        <p class="text-sm console-dp-run">
            @if ($deletion['at'] === null)
                {{ __('No case has been deleted yet.') }}
            @else
                {{ __(':at · :cases reduced to a tombstone that day', ['at' => $deletion['at'], 'cases' => trans_choice(':count case|:count cases', $deletion['cases'])]) }}
                ·
                @if ($deletion['changed'] === 0)
                    {{ __('their certificates match') }}
                @else
                    <span class="console-dp-alert">{{ trans_choice(':count certificate no longer matches|:count certificates no longer match', $deletion['changed']) }}</span>
                @endif
            @endif
            · {{ trans_choice(':count legal hold in force|:count legal holds in force', $deletion['holds']) }}
            · <a class="underline" href="{{ \App\Filament\Admin\Pages\DeletionCertificatesPage::getUrl() }}">{{ __('Deletion certificates') }}</a>
        </p>
    </x-filament::section>

    <x-filament::tabs :label="__('Data protection registers')">
        @foreach ($overview['tabs'] as $tab)
            <x-filament::tabs.item
                :active="$tab['active']"
                :badge="(string) $tab['count']"
                :badge-color="$tab['color']"
                wire:click="{{ $tab['click'] }}"
            >
                {{ $tab['label'] }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @foreach ($overview['tabs'] as $tab)
        @if ($tab['active'])
            <x-filament::section :heading="$tab['label']" :description="$tab['note']">
                <x-slot name="afterHeader">
                    <x-filament::link :href="$overview['page']['url']" icon="heroicon-m-arrow-right" icon-position="after">{{ $overview['page']['label'] }}</x-filament::link>
                </x-slot>

                @if ($overview['rows'] === [])
                    <p class="text-sm">{{ $overview['empty'] }}</p>
                @else
                    <div class="console-dp-wrap">
                        <table class="w-full text-sm console-dp-table">
                            <thead>
                                <tr>
                                    @foreach ($overview['columns'] as $heading)
                                        <th class="text-start" scope="col">{{ $heading }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($overview['rows'] as $row)
                                    <tr @class(['console-dp-alert-row' => $row['alert']])>
                                        @foreach ($row['cells'] as $cell)
                                            <td>{{ $cell === '' ? '—' : $cell }}</td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>
        @endif
    @endforeach
</x-filament-panels::page>
