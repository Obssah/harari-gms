@php($changes = $this->changes())
<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Who joined, whose roles changed and who left, newest first. A leaver\'s roles and sessions end the moment the account is disabled; the cases they had accepted are handed on by a supervisor in the staff console, so none is shown here. The actions are on Account requests, Role requests and Users & roles. Times are in Addis Ababa.') }}
    </p>

    @foreach ([
        ['heading' => __('Joiners'), 'rows' => $changes['joiners'], 'empty' => __('No account has been approved yet.'), 'url' => \App\Filament\Admin\Pages\AccountRequestsPage::getUrl(), 'link' => __('Open Account requests')],
        ['heading' => __('Role changes'), 'rows' => $changes['roles'], 'empty' => __('No role has been granted through a request or ended yet.'), 'url' => \App\Filament\Admin\Pages\RoleRequestsPage::getUrl(), 'link' => __('Open Role requests')],
        ['heading' => __('Leavers'), 'rows' => $changes['leavers'], 'empty' => __('No account has been disabled.'), 'url' => \App\Filament\Admin\Pages\StaffAccountsPage::getUrl(), 'link' => __('Open Users & roles')],
    ] as $part)
        <x-filament::section :heading="$part['heading']">
            <x-slot name="afterHeader">
                <x-filament::link :href="$part['url']" icon="heroicon-m-arrow-right" icon-position="after">{{ $part['link'] }}</x-filament::link>
            </x-slot>
            @if ($part['rows'] === [])
                <p class="text-sm">{{ $part['empty'] }}</p>
            @else
                <div class="console-dp-wrap">
                    <table class="w-full text-sm console-dp-table">
                        <thead>
                            <tr>
                                <th class="text-start" scope="col">{{ __('Person') }}</th>
                                @if ($loop->index === 0)
                                    <th class="text-start" scope="col">{{ __('Approved') }}</th>
                                    <th class="text-start" scope="col">{{ __('Approved by') }}</th>
                                    <th class="text-start" scope="col">{{ __('Status') }}</th>
                                @elseif ($loop->index === 1)
                                    <th class="text-start" scope="col">{{ __('Change') }}</th>
                                    <th class="text-start" scope="col">{{ __('When') }}</th>
                                @else
                                    <th class="text-start" scope="col">{{ __('Disabled') }}</th>
                                    <th class="text-start" scope="col">{{ __('Status') }}</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($part['rows'] as $row)
                                <tr>
                                    <td>{{ $row['name'] }}</td>
                                    @if ($loop->parent->index === 0)
                                        <td>{{ $row['at'] }}</td>
                                        <td>{{ $row['by'] }}</td>
                                        <td><x-filament::badge :color="$row['color']">{{ $row['state'] }}</x-filament::badge></td>
                                    @elseif ($loop->parent->index === 1)
                                        <td><x-filament::badge :color="$row['color']">{{ $row['change'] }}</x-filament::badge></td>
                                        <td>{{ $row['at'] }}</td>
                                    @else
                                        <td>{{ $row['at'] }}</td>
                                        <td><x-filament::badge color="gray">{{ __('Roles and sessions ended') }}</x-filament::badge></td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
