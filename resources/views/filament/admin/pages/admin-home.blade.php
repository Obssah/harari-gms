<x-filament-panels::page>
    @php($home = $this->home())

    {{-- The admin home (issue #1155): what waits for a decision, then the state of the system, each card only for those its page opens for. --}}
    <div class="console-home">
        <p class="console-home-roles">
            <span class="console-home-roles-label">{{ __('Your roles') }}</span>
            @foreach ($home['roles'] as $role)
                <span class="console-home-chip">{{ $role }}</span>
            @endforeach
        </p>

        @if ($home['administrators'] !== null && $home['administrators'] < 2)
            <div class="console-home-notice" role="status">
                <h2 class="console-home-card-title">{{ __('Only one administrator is active') }}</h2>
                <p>{{ __('Giving a role, opening a staff account and resetting a sign-in each need a second administrator to decide (the two-person rule). Until a second administrator exists, those requests can be made but not decided.') }}</p>
            </div>
        @endif

        @if ($home['decisions'] !== null)
            <x-filament::section :heading="__('Waiting for a decision')" :description="__('Under the two-person rule, the administrator who asked, or the person the request is about, cannot decide it.')">
                <ul class="console-stats">
                    @foreach ($home['decisions']['rows'] as $row)
                        <li>
                            <a href="{{ $row['url'] }}" @class(['console-stat', 'console-home-tile-link', 'console-stat-alert' => $row['mine'] > 0])>
                                <span class="console-stat-label">{{ $row['label'] }}</span>
                                <span class="console-stat-count" aria-hidden="true">{{ $row['mine'] }}</span>
                                <span class="sr-only">{{ __(':count for you to decide', ['count' => $row['mine']]) }}</span>
                                <span class="console-home-tile-note">
                                    @if ($row['others'] > 0)
                                        {{ __(':count yours, waiting for another administrator', ['count' => $row['others']]) }}
                                    @else
                                        {{ __('for you to decide') }}
                                    @endif
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif

        <div class="console-home-cards">
            @if ($home['people'] !== null)
                <a class="console-home-card console-home-card-link" href="{{ $home['people']['url'] }}">
                    <span class="console-home-card-title">{{ __('Staff') }}</span>
                    <span class="console-home-figure"><span>{{ $home['people']['active'] }}</span> {{ __('active accounts') }}</span>
                    <span class="console-home-card-about">
                        {{ __(':none without a role · :mfa without the two-step check · :locked locked', ['none' => $home['people']['no_role'], 'mfa' => $home['people']['no_mfa'], 'locked' => $home['people']['locked']]) }}
                    </span>
                </a>
            @endif

            @if ($home['channels'] !== null)
                <a class="console-home-card console-home-card-link" href="{{ $home['channels']['url'] }}">
                    <span class="console-home-card-title">{{ __('Outside channels') }}</span>
                    <span class="console-home-list">
                        @foreach ($home['channels']['rows'] as $channel)
                            <span class="console-home-list-row">
                                <span>{{ $channel['channel'] }}</span>
                                <x-filament::badge :color="$channel['paused'] ? 'warning' : 'success'">{{ $channel['paused'] ? __('Paused') : __('Open') }}</x-filament::badge>
                            </span>
                        @endforeach
                    </span>
                </a>
            @endif

            @if ($home['health'] !== null)
                <a class="console-home-card console-home-card-link" href="{{ $home['health']['url'] }}">
                    <span class="console-home-card-title">{{ __('System health') }}</span>
                    @if ($home['health']['failing'] === [])
                        <span class="console-home-figure"><span>{{ $home['health']['ok'] }}</span> {{ __('checks passing') }}</span>
                    @else
                        <span class="console-home-figure console-home-figure-bad"><span>{{ count($home['health']['failing']) }}</span> {{ __('checks need attention') }}</span>
                        <span class="console-home-card-about">{{ implode(', ', $home['health']['failing']) }}</span>
                    @endif
                    <span class="console-home-card-about">
                        @if ($home['health']['checked_at'] === null)
                            {{ __('The checks have not run yet.') }}
                        @else
                            {{ __('Last checked :at', ['at' => $home['health']['checked_at']]) }}
                        @endif
                        @if ($home['health']['not_run'] > 0)
                            · {{ __(':count not run', ['count' => $home['health']['not_run']]) }}
                        @endif
                    </span>
                </a>
            @endif

            @if ($home['switches'] !== null)
                <a class="console-home-card console-home-card-link" href="{{ $home['switches']['url'] }}">
                    <span class="console-home-card-title">{{ __('Features and AI') }}</span>
                    <span class="console-home-figure"><span>{{ $home['switches']['flags_on'] }}</span> {{ __('of :count features on', ['count' => $home['switches']['flags']]) }}</span>
                    <span class="console-home-card-about">{{ __(':on of :count AI switches on', ['on' => $home['switches']['ai_on'], 'count' => $home['switches']['ai']]) }}</span>
                </a>
            @endif

            @if ($home['content'] !== null)
                <a class="console-home-card console-home-card-link" href="{{ $home['content']['questionnaires_url'] }}">
                    <span class="console-home-card-title">{{ __('Questionnaires') }}</span>
                    <span class="console-home-figure"><span>{{ $home['content']['drafts'] }}</span> {{ trans_choice('draft not published yet|drafts not published yet', $home['content']['drafts']) }}</span>
                    <span class="console-home-card-about">{{ __('A published version never changes; cases keep the version they were filed with.') }}</span>
                </a>
                <a class="console-home-card console-home-card-link" href="{{ $home['content']['holidays_url'] }}">
                    <span class="console-home-card-title">{{ __('Holidays') }}</span>
                    <span @class(['console-home-figure', 'console-home-figure-bad' => $home['content']['unconfirmed'] > 0])><span>{{ $home['content']['unconfirmed'] }}</span> {{ trans_choice('waits for a second content owner|wait for a second content owner', $home['content']['unconfirmed']) }}</span>
                    <span class="console-home-card-about">{{ __('Ethiopian year :year. A holiday counts for the clocks once it is confirmed.', ['year' => $home['content']['year']]) }}</span>
                </a>
            @endif

            @if ($home['privacy'] !== null)
                <a class="console-home-card console-home-card-link" href="{{ $home['privacy']['url'] }}">
                    <span class="console-home-card-title">{{ __('Data protection') }}</span>
                    <span class="console-home-figure"><span>{{ $home['privacy']['requests'] }}</span> {{ trans_choice('data-subject request open|data-subject requests open', $home['privacy']['requests']) }}</span>
                    <span class="console-home-list">
                        @foreach ($home['privacy']['notes'] as $note)
                            <span class="console-home-card-about">{{ $note }}</span>
                        @endforeach
                    </span>
                </a>
            @endif

            @if ($home['shutdown'] !== null)
                <a class="console-home-card console-home-card-link" href="{{ $home['shutdown']['url'] }}">
                    <span class="console-home-card-title">{{ __('Shutdowns') }}</span>
                    @if ($home['shutdown']['since'] !== null)
                        <span class="console-home-figure console-home-figure-bad">{{ __('A shutdown is in force') }}</span>
                        <span class="console-home-card-about">{{ __('Since :at. Every running clock is paused until it ends.', ['at' => $home['shutdown']['since']]) }}</span>
                    @else
                        <span class="console-home-figure console-home-figure-good">{{ __('No shutdown in force') }}</span>
                        <span class="console-home-card-about">
                            @if ($home['shutdown']['last_ended'] === null)
                                {{ __('None has been declared.') }}
                            @else
                                {{ __('The last one ended :at.', ['at' => $home['shutdown']['last_ended']]) }}
                            @endif
                        </span>
                    @endif
                </a>
            @endif

            @if ($home['audit'] !== null)
                <a class="console-home-card console-home-card-link" href="{{ $home['audit']['url'] }}">
                    <span class="console-home-card-title">{{ __('Audit chain') }}</span>
                    @if ($home['audit']['sound'] === null)
                        <span class="console-home-figure">{{ __('Not checked yet') }}</span>
                    @elseif ($home['audit']['sound'])
                        <span class="console-home-figure console-home-figure-good">{{ __('Sound') }}</span>
                    @else
                        <span class="console-home-figure console-home-figure-bad">{{ __('A break was found') }}</span>
                    @endif
                    <span class="console-home-card-about">
                        @if ($home['audit']['checked_at'] !== null)
                            {{ __('Last checked :at', ['at' => $home['audit']['checked_at']]) }} ·
                        @endif
                        {{ __(':count events since the last anchor', ['count' => $home['audit']['since_anchor']]) }}
                    </span>
                </a>
            @endif
        </div>

        @if ($home['coverage'] !== null)
            <x-filament::section :heading="__('Translations')" :description="__('Approved texts in each language; a language is offered to citizens once its citizen texts are complete.')">
                <ul class="console-home-bars">
                    @foreach ($home['coverage']['rows'] as $row)
                        @php($share = $row['keys'] > 0 ? intdiv($row['approved'] * 100, $row['keys']) : 0)
                        <li>
                            <span class="console-home-bar-label">{{ $row['locale'] }}</span>
                            <meter class="console-home-meter" min="0" max="100" value="{{ $share }}">{{ $share }}%</meter>
                            <span class="console-home-bar-value">{{ __(':approved of :keys approved', ['approved' => $row['approved'], 'keys' => $row['keys']]) }}</span>
                            <x-filament::badge :color="$row['ready'] ? 'success' : 'gray'">{{ $row['ready'] ? __('Citizen texts ready') : __('Citizen texts incomplete') }}</x-filament::badge>
                        </li>
                    @endforeach
                </ul>
                <p class="console-home-actions"><a class="console-home-link" href="{{ $home['coverage']['url'] }}">{{ __('Open translations') }}</a></p>
            </x-filament::section>
        @endif

        @include('filament.pages.partials.home-map', ['map' => $home['map']])

        <p class="console-home-actions">
            <a class="console-home-link" href="{{ $home['staff_url'] }}">{{ __('Go to the staff console') }}</a>
        </p>
    </div>
</x-filament-panels::page>
