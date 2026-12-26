<x-filament-panels::page>
    <p class="text-sm">
        {{ __('A new role is asked for on Role requests and approved by a second administrator. Ending a role or disabling an account takes a reason and a fresh authenticator code. You cannot change your own account here.') }}
    </p>

    @php($summary = $this->summary())
    {{-- The prototype's D11 summary (issue #1233). --}}
    <div class="console-exec-grid">
        <x-filament::section :heading="__('Invited, not in yet')" :description="trans_choice(':count account request waits for a second administrator.|:count account requests wait for a second administrator.', $summary['pending'])">
            @if ($summary['invited'] === [])
                <p class="text-sm">{{ __('Everyone invited has joined.') }}</p>
            @else
                <ul class="console-admin-switches">
                    @foreach ($summary['invited'] as $person)
                        <li>
                            <span>{{ $person['name'] }} <span class="console-admin-tile-note">{{ $person['email'] }}</span></span>
                            <span>
                                <x-filament::badge :color="$person['color']">{{ $person['state'] }}</x-filament::badge>
                                @if ($person['until'] !== null)
                                    <span class="console-admin-tile-note">{{ __('Link valid until :at', ['at' => $person['until']]) }}</span>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>

        <x-filament::section :heading="__('Scopes')" :description="__('Roles in force, active accounts only, by what they cover.')">
            <dl class="console-admin-facts">
                <dt>{{ __('The whole region') }}</dt><dd>{{ $summary['scopes']['region'] }}</dd>
                <dt>{{ __('One office') }}</dt><dd>{{ $summary['scopes']['office'] }}</dd>
                <dt>{{ __('One unit') }}</dt><dd>{{ $summary['scopes']['unit'] }}</dd>
                <dt>{{ __('The independent queue') }}</dt><dd>{{ $summary['scopes']['independent_queue'] }}</dd>
                <dt>{{ __('One language') }}</dt><dd>{{ $summary['scopes']['locale'] }}</dd>
            </dl>
            <p class="text-sm console-admin-tile-note">{{ __('A role opens only the cases in its scope. An account linked to an official is kept from the open cases that name that official, or an official in a position they manage, whatever its roles.') }}</p>
        </x-filament::section>
    </div>

    {{ $this->table }}
</x-filament-panels::page>
