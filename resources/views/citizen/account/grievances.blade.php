{{-- Screen A25: My grievances, the signed-in account's identified grievances (issue #884; Q149, Q257), and the way to file under the account (issue #886; Q258) and to its name and sign-ins (issue #890; Q260). Stages are the public ones. Header band, each grievance as a card with its stage as a pill, the next steps as tiles and sign out in its own row (design refresh, issue #996). --}}
<x-citizen.layout :title="__('account.cases.title')">
    <div class="page-head">
        <div class="wrap">
            <p class="eyebrow">{{ __('account.eyebrow') }}</p>
            <h1>{{ __('account.cases.title') }}</h1>
            <p class="page-lead">{{ __('account.cases.hint') }}</p>
            <span class="page-head-art"><x-citizen.spot name="account" /></span>
        </div>
    </div>
    <div class="wrap page-body">
        @if ($made)
            <p class="notice notice-ok" role="status" data-account="made">{{ __('account.create.made') }}</p>
        @endif
        @if ($warn)
            <p class="notice notice-warn" role="alert" data-account="failed-tries">{{ __('account.cases.failed_tries') }}</p>
        @endif
        @if ($cases === [])
            <p class="notice notice-info" data-account="none">{{ __('account.cases.none') }}</p>
        @else
            <ol class="my-cases case-cards" data-account="cases">
                @foreach ($cases as $case)
                    <li data-stage="{{ $case['stage'] }}">
                        <span class="kind-icon"><x-citizen.icon name="track" /></span>
                        <div class="case-card-text">
                            <p><strong class="case-ref" translate="no">{{ $case['reference'] }}</strong></p>
                            <p class="stage-name">{{ __('track.stage.'.$case['stage']) }}</p>
                            <p class="hint">{{ __('account.cases.filed', ['date' => $case['filed']]) }}</p>
                        </div>
                        <form method="post" action="{{ route('citizen.account.open', ['case' => $case['id']]) }}">
                            @csrf
                            <button class="button" type="submit">{{ __('account.cases.open') }}</button>
                        </form>
                    </li>
                @endforeach
            </ol>
        @endif
        <ul class="hand-tiles hand-tiles-two account-tiles">
            <li data-pages="file"><span class="hand-icon"><x-citizen.icon name="file" /></span><a href="{{ route('citizen.filing.how') }}" data-account="file">{{ __('account.cases.file') }}</a></li>
            <li><span class="hand-icon"><x-citizen.icon name="key" /></span><a href="{{ route('citizen.account.details') }}" data-account="details">{{ __('account.details.link') }}</a></li>
        </ul>
        <div class="sign-out-row">
            <span class="hand-icon"><x-citizen.icon name="leave" /></span>
            <p class="hint">{{ __('account.sign_out_hint') }}</p>
            <form method="post" action="{{ route('citizen.sign-out') }}">
                @csrf
                <button class="button button-quiet" type="submit" data-account="sign-out">{{ __('account.sign_out') }}</button>
            </form>
        </div>
    </div>
</x-citizen.layout>
