{{-- Screens A17-A19: the grievance as its filer sees it, and its thread with the office (issues #846, #848; Q238, Q239). Texts keep their own language. --}}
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
            <section class="case" id="case-{{ $case['id'] }}" data-stage="{{ $case['stage'] }}">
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
                <div class="thread" data-case="thread">
                    <h2>{{ __('track.messages') }}</h2>
                    @if (session(\App\Http\Controllers\Citizen\TrackedCaseMessages::SENT) === 'message-'.$case['id'])
                        <p class="notice notice-ok" role="status" data-thread="sent">{{ __('track.message.sent') }}</p>
                    @elseif (session(\App\Http\Controllers\Citizen\TrackedCaseMessages::SENT) === 'answer-'.$case['id'])
                        <p class="notice notice-ok" role="status" data-thread="answered">{{ __('track.question.sent') }}</p>
                    @endif
                    @if ($case['messages'] === [])
                        <p class="hint" data-thread="none">{{ __('track.messages.none') }}</p>
                    @else
                        <ol class="messages">
                            @foreach ($case['messages'] as $message)
                                <li @class(['message', 'message-mine' => $message['mine'], 'message-question' => $message['question']]) data-from="{{ $message['mine'] ? 'you' : 'office' }}">
                                    <p class="message-from">{{ $message['from'] }}@if ($message['question']) · {{ __('track.question.mark') }}@endif <span class="hint">{{ $message['on'] }}</span></p>
                                    @if ($message['body'] === null)
                                        <p class="hint">{{ __('track.message.removed') }}</p>
                                    @else
                                        <p class="message-body" lang="{{ $message['language'] ?? 'und' }}">{{ $message['body'] }}</p>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    @endif
                    @if ($case['question'] === null && $errors->has('answer-'.$case['id']))
                        <p class="notice notice-warn" role="alert" data-thread="answer-error">{{ $errors->first('answer-'.$case['id']) }}</p>
                    @endif
                    @if ($case['question'] !== null)
                        @php($field = 'answer-'.$case['id'])
                        <form class="form notice notice-warn" method="post" action="{{ route('citizen.track.answer', ['case' => $case['id']]) }}" data-thread="question">
                            @csrf
                            <p><strong>{{ __('track.question', ['date' => $case['question']]) }}</strong></p>
                            <p>{{ __('track.question.text') }}</p>
                            <div class="field">
                                <label for="{{ $field }}">{{ __('track.question.answer') }}</label>
                                <textarea id="{{ $field }}" name="body" rows="5" maxlength="{{ $max }}" required @if ($errors->has($field))aria-invalid="true" aria-describedby="{{ $field }}-error"@endif>{{ old($field) }}</textarea>
                                @error($field)
                                    <p class="error" id="{{ $field }}-error">{{ $message }}</p>
                                @enderror
                            </div>
                            <button class="button" type="submit">{{ __('track.question.send') }}</button>
                        </form>
                    @endif
                    @php($field = 'message-'.$case['id'])
                    <form class="form" method="post" action="{{ route('citizen.track.message', ['case' => $case['id']]) }}" data-thread="write">
                        @csrf
                        <div class="field">
                            <label for="{{ $field }}">{{ __('track.message.label') }}</label>
                            <textarea id="{{ $field }}" name="body" rows="5" maxlength="{{ $max }}" required aria-describedby="{{ $field }}-hint{{ $errors->has($field) ? ' '.$field.'-error' : '' }}"@if ($errors->has($field)) aria-invalid="true"@endif>{{ old($field) }}</textarea>
                            <p class="hint" id="{{ $field }}-hint">{{ __('track.message.hint') }}</p>
                            @error($field)
                                <p class="error" id="{{ $field }}-error">{{ $message }}</p>
                            @enderror
                        </div>
                        <button class="button" type="submit">{{ __('track.message.send') }}</button>
                    </form>
                </div>
            </section>
        @endforeach
    </div>
</x-citizen.layout>
