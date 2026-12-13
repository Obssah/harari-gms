{{-- Screen A17: the grievance as its filer sees it (issue #846; Q238). Texts the office wrote keep their own language. --}}
<x-citizen.layout :title="__('track.title')">
    <div class="wrap narrow">
        <form class="leave" method="post" action="{{ route('citizen.track.leave') }}">
            @csrf
            <button class="button button-quiet" type="submit">{{ __('track.leave') }}</button>
            <span class="hint">{{ __('track.leave_text') }}</span>
        </form>
        @if ($warning)
            <p class="notice notice-warn" role="alert" data-track="failed-since-open">{{ __('api.receipt.failed_since_open') }}</p>
        @endif
        @foreach ($cases as $case)
            <section class="case" data-stage="{{ $case['stage'] }}">
                <h1>{{ __('track.reference', ['reference' => $case['reference']]) }}</h1>
                <div class="stage">
                    <p class="stage-name">{{ __('track.stage.'.$case['stage']) }}</p>
                    <p>{{ __('track.stage.'.$case['stage'].'_text') }}</p>
                    <p class="hint">{{ __('track.stage_since', ['date' => $case['since']]) }}</p>
                </div>
                @if ($case['expected_by'] !== null)
                    <p data-case="expected-by">{{ __('track.expected_by', ['date' => $case['expected_by']]) }}</p>
                @endif
                @if ($case['interim'] !== null)
                    <div class="notice notice-info" data-case="interim">
                        <p>{{ __('track.interim', ['date' => $case['interim']['new_date']]) }}</p>
                        <p lang="{{ $case['interim']['language'] }}">{{ $case['interim']['explanation'] }}</p>
                    </div>
                @endif
                @if ($case['resolution'] !== null)
                    <div class="notice notice-ok" data-case="resolution">
                        <p>{{ __('letter.t12') }}</p>
                        @if ($case['resolution']['explanation'] !== null)
                            <p lang="{{ $case['resolution']['language'] ?? 'und' }}">{{ $case['resolution']['explanation'] }}</p>
                        @endif
                        @if ($case['resolution']['corrective_action'] !== null)
                            <p>{{ __('letter.t12.corrective_action') }}</p>
                            <p lang="{{ $case['resolution']['language'] ?? 'und' }}">{{ $case['resolution']['corrective_action'] }}</p>
                        @endif
                        <p class="hint">{{ __('track.decided_on', ['date' => $case['resolution']['on']]) }}</p>
                    </div>
                @endif
                @if ($case['appeal'] !== null)
                    <div class="notice notice-info" data-case="appeal">
                        <p>{{ $case['appeal']['upheld'] ? __('letter.t17') : __('letter.t18') }}</p>
                        @if ($case['appeal']['reasons'] !== null)
                            <p>{{ __('letter.reasons') }}</p>
                            <p lang="{{ $case['appeal']['language'] ?? 'und' }}">{{ $case['appeal']['reasons'] }}</p>
                        @endif
                        <p class="hint">{{ __('track.decided_on', ['date' => $case['appeal']['on']]) }}</p>
                    </div>
                @endif
                @if ($case['early'] !== null)
                    <div class="notice notice-warn" data-case="early-closure">
                        @if ($case['early']['redirected'])
                            <p>{{ __('letter.t4.redirected', ['referral' => $case['early']['referral'], 'contact' => $case['early']['contact']]) }}</p>
                            @if ($case['early']['hours'] !== null)
                                <p>{{ __('letter.t4.referral_hours', ['hours' => $case['early']['hours']]) }}</p>
                            @endif
                        @else
                            <p>{{ __('letter.t4.not_accepted') }}</p>
                        @endif
                        @if ($case['early']['explanation'] !== null)
                            <p lang="{{ $case['early']['language'] ?? 'und' }}">{{ $case['early']['explanation'] }}</p>
                        @endif
                    </div>
                @endif
            </section>
        @endforeach
    </div>
</x-citizen.layout>
