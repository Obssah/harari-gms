{{-- Screen A25: My grievances, the signed-in account's identified grievances (issue #884; Q149, Q257), and the way to file under the account (issue #886; Q258) and to its name and sign-ins (issue #890; Q260). Stages are the public ones. --}}
<x-citizen.layout :title="__('account.cases.title')">
    <div class="wrap narrow">
        <h1>{{ __('account.cases.title') }}</h1>
        @if ($warn)
            <p class="notice notice-warn" role="alert" data-account="failed-tries">{{ __('account.cases.failed_tries') }}</p>
        @endif
        @if ($cases === [])
            <p data-account="none">{{ __('account.cases.none') }}</p>
        @else
            <ol class="my-cases" data-account="cases">
                @foreach ($cases as $case)
                    <li data-stage="{{ $case['stage'] }}">
                        <p><strong translate="no">{{ $case['reference'] }}</strong></p>
                        <p class="stage-name">{{ __('track.stage.'.$case['stage']) }}</p>
                        <p class="hint">{{ __('account.cases.filed', ['date' => $case['filed']]) }}</p>
                        <form method="post" action="{{ route('citizen.account.open', ['case' => $case['id']]) }}">
                            @csrf
                            <button class="button button-quiet" type="submit">{{ __('account.cases.open') }}</button>
                        </form>
                    </li>
                @endforeach
            </ol>
        @endif
        <p class="hint">{{ __('account.cases.hint') }}</p>
        <p><a class="button" href="{{ route('citizen.filing.how') }}" data-account="file">{{ __('account.cases.file') }}</a></p>
        <p><a href="{{ route('citizen.account.details') }}" data-account="details">{{ __('account.details.link') }}</a></p>
        <form method="post" action="{{ route('citizen.sign-out') }}">
            @csrf
            <button class="button button-quiet" type="submit" data-account="sign-out">{{ __('account.sign_out') }}</button>
        </form>
        <p class="hint">{{ __('account.sign_out_hint') }}</p>
    </div>
</x-citizen.layout>
