<x-filament-panels::page>
    <p class="text-sm">
        {{ __('These are the places where you are signed in. End any session you do not recognise, then change your password.') }}
    </p>

    @if (\App\Support\Auth\DemoMode::session())
        <p class="text-sm">{{ __('This is a demo account: everyone who chose this role on the sign-in page shares it, so its sessions cannot be ended here.') }}</p>
    @elseif (count($this->getSessions()) > 1)
        <div>
            <x-filament::button color="danger" size="sm" wire:click="endOtherSessions">
                {{ __('End all other sessions') }}
            </x-filament::button>
        </div>
    @endif

    <table class="w-full text-sm">
        <thead>
            <tr>
                <th scope="col" class="text-start">{{ __('Started') }}</th>
                <th scope="col" class="text-start">{{ __('Last used') }}</th>
                <th scope="col"><span class="sr-only">{{ __('Action') }}</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($this->getSessions() as $session)
                <tr wire:key="session-{{ $session['handle'] }}">
                    <td>{{ $session['started'] }}</td>
                    <td>{{ $session['last_seen'] }}</td>
                    <td class="text-end">
                        @if ($session['current'])
                            {{ __('This session') }}
                        @elseif (\App\Support\Auth\DemoMode::session())
                            {{ __('Another visitor') }}
                        @else
                            <x-filament::button color="danger" size="sm" wire:click="endSession('{{ $session['handle'] }}')">
                                {{ __('End session') }}
                            </x-filament::button>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</x-filament-panels::page>
