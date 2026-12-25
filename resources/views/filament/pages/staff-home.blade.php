<x-filament-panels::page>
    @php($home = $this->home())

    {{-- The staff home (issue #1155): C02 of the Gate D prototype, then a card for each other kind of work the person's roles give. --}}
    <div class="console-home">
        <p class="console-home-roles">
            @if ($home['roles'] === [])
                {{ __('Signed in. No role is given to you yet.') }}
            @else
                <span class="console-home-roles-label">{{ __('Your roles') }}</span>
                @foreach ($home['roles'] as $role)
                    <span class="console-home-chip">{{ $role }}</span>
                @endforeach
            @endif
        </p>

        @if ($home['work'] !== null)
            @php($work = $home['work'])
            <ul class="console-stats console-home-tiles">
                @foreach ($work['tiles'] as $tile)
                    <li @class([
                        'console-stat',
                        'console-stat-busy' => $tile['count'] > 0 && $tile['tone'] === 'busy',
                        'console-stat-alert' => $tile['count'] > 0 && $tile['tone'] === 'alert',
                        'console-stat-danger' => $tile['count'] > 0 && $tile['tone'] === 'danger',
                    ])>
                        <span class="console-stat-label" aria-hidden="true">{{ $tile['label'] }}</span>
                        <span class="console-stat-count" aria-hidden="true">{{ $tile['count'] }}</span>
                        <span class="sr-only">{{ __(':queue: :count', ['queue' => $tile['label'], 'count' => $tile['count']]) }}</span>
                    </li>
                @endforeach
            </ul>

            <div class="console-home-grid">
                <x-filament::section :heading="__('Needs action today')" :description="__('Breached and at-risk deadlines first, then interim replies and escalations. Addis Ababa time.')">
                    @if ($work['today']['rows'] === [])
                        <p class="console-home-empty">{{ __('Nothing needs action today. Well done.') }}</p>
                    @else
                        <table class="w-full text-sm">
                            <thead>
                                <tr>
                                    <th class="text-start">{{ __('Case') }}</th>
                                    <th class="text-start">{{ __('What') }}</th>
                                    <th class="text-start">{{ __('Due') }}</th>
                                    <th class="text-start"><span class="sr-only">{{ __('Health') }}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($work['today']['rows'] as $row)
                                    <tr>
                                        <td><a class="console-home-ref" href="{{ $row['url'] }}">{{ $row['reference'] }}</a></td>
                                        <td>{{ $row['what'] }}</td>
                                        <td>{{ $row['when'] }}</td>
                                        <td><x-filament::badge :color="$row['tone']">{{ $row['badge'] }}</x-filament::badge></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        @if ($work['today']['more'] > 0)
                            <p class="console-home-more">{{ __('And :count more on My work.', ['count' => $work['today']['more']]) }}</p>
                        @endif
                    @endif
                    <p class="console-home-actions">
                        <a class="console-home-link" href="{{ $work['my_work_url'] }}">{{ __('Open My work') }}</a>
                        <a class="console-home-link" href="{{ $work['queues_url'] }}">{{ __('Open the queues') }}</a>
                    </p>
                </x-filament::section>

                @include('filament.pages.partials.home-activity', ['activity' => $home['activity']])
            </div>

            @if ($work['queues'] !== [])
                <x-filament::section :heading="__('Your queues')" :description="__('How many cases wait in each queue tab you may open.')">
                    <ul class="console-stats">
                        @foreach ($work['queues'] as $queue)
                            <li>
                                <a href="{{ $work['queues_url'] }}" @class([
                                    'console-stat',
                                    'console-home-tile-link',
                                    'console-stat-alert' => $queue['count'] > 0 && in_array($queue['key'], ['at_risk_or_breached', 'escalated_to_me', 'on_hold_review_due'], true),
                                    'console-stat-busy' => $queue['count'] > 0,
                                ])>
                                    <span class="console-stat-count" aria-hidden="true">{{ $queue['count'] }}</span>
                                    <span class="console-stat-label" aria-hidden="true">{{ $queue['label'] }}</span>
                                    <span class="sr-only">{{ __(':queue: :count', ['queue' => $queue['label'], 'count' => $queue['count']]) }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </x-filament::section>
            @endif
        @endif

        @if ($home['intake'] !== null || $home['help'] !== null || $home['translation'] !== null || $home['unseal'] !== null)
            <div class="console-home-cards">
                @if ($home['intake'] !== null)
                    <section class="console-home-card">
                        <h2 class="console-home-card-title">{{ __('Front desk') }}</h2>
                        <p class="console-home-figure"><span>{{ $home['intake']['call_backs'] }}</span> {{ __('call-back requests open') }}</p>
                        <p class="console-home-actions">
                            <a class="console-home-link" href="{{ $home['intake']['file_url'] }}">{{ __('File for a visitor') }}</a>
                            <a class="console-home-link" href="{{ $home['intake']['call_backs_url'] }}">{{ __('Call-backs') }}</a>
                        </p>
                    </section>
                @endif
                @if ($home['help'] !== null)
                    <section class="console-home-card">
                        <h2 class="console-home-card-title">{{ __('Help asked of your office') }}</h2>
                        <p class="console-home-figure"><span>{{ $home['help']['open'] }}</span> {{ __('open') }}
                            @if ($home['help']['overdue'] > 0)
                                <x-filament::badge color="danger">{{ __(':count overdue', ['count' => $home['help']['overdue']]) }}</x-filament::badge>
                            @endif
                        </p>
                        <p class="console-home-actions"><a class="console-home-link" href="{{ $home['help']['url'] }}">{{ __('Open help requests') }}</a></p>
                    </section>
                @endif
                @if ($home['translation'] !== null)
                    <section class="console-home-card">
                        <h2 class="console-home-card-title">{{ __('Translation') }}</h2>
                        <p class="console-home-figure"><span>{{ $home['translation']['waiting'] }}</span> {{ __('texts waiting for a translator') }}</p>
                        <p class="console-home-actions"><a class="console-home-link" href="{{ $home['translation']['url'] }}">{{ __('Open translation requests') }}</a></p>
                    </section>
                @endif
                @if ($home['unseal'] !== null)
                    <section class="console-home-card">
                        <h2 class="console-home-card-title">{{ __('Sealed identities') }}</h2>
                        <p class="console-home-figure"><span>{{ $home['unseal']['pending'] }}</span> {{ __('unseal requests waiting for a decision') }}</p>
                        <p class="console-home-actions"><a class="console-home-link" href="{{ $home['unseal']['url'] }}">{{ __('Open unseal requests') }}</a></p>
                    </section>
                @endif
            </div>
        @endif

        @if ($home['oversight'] !== [])
            <x-filament::section :heading="__('Oversight')" :description="__('The region\'s figures, for the President\'s Office and office heads.')">
                <div class="console-home-cards">
                    @foreach ($home['oversight'] as $card)
                        <a class="console-home-card console-home-card-link" href="{{ $card['url'] }}">
                            <span class="console-home-card-title">{{ $card['label'] }}</span>
                            <span class="console-home-card-about">{{ $card['about'] }}</span>
                        </a>
                    @endforeach
                </div>
            </x-filament::section>
        @endif

        @if ($home['work'] === null)
            @if ($home['roles'] === [] || ($home['intake'] === null && $home['help'] === null && $home['translation'] === null && $home['unseal'] === null && $home['oversight'] === []))
                <section class="console-home-card console-home-welcome">
                    <h2 class="console-home-card-title">{{ __('No case work is given to you yet') }}</h2>
                    <p>{{ __('The case pages appear here once an administrator gives you a case role, such as case officer, triage officer or intake clerk, and a second administrator approves it. Your sign-in and two-step check are set up.') }}</p>
                    @if ($home['admin_url'] !== null)
                        <p>{{ __('You run the system: accounts, roles, categories, deadlines, channels and texts are in the admin console.') }}</p>
                        <p class="console-home-actions"><a class="console-home-button" href="{{ $home['admin_url'] }}">{{ __('Go to the admin console') }}</a></p>
                    @endif
                </section>
            @endif
            @include('filament.pages.partials.home-activity', ['activity' => $home['activity']])
        @endif

        @if ($home['shortcuts'] !== [])
            <nav class="console-home-shortcuts" aria-label="{{ __('Shortcuts') }}">
                @foreach ($home['shortcuts'] as $group)
                    <div class="console-home-shortcut-group">
                        <h2 class="console-home-shortcut-title">{{ $group['group'] }}</h2>
                        <ul>
                            @foreach ($group['links'] as $link)
                                <li><a class="console-home-link" href="{{ $link['url'] }}">{{ $link['label'] }}</a></li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </nav>
        @endif
    </div>
</x-filament-panels::page>
