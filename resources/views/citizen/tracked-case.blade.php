{{-- Screens A12, A17-A19, A21-A24, A26, A27b: the grievance as its filer sees it, with its hearings and shutdown pauses, its letters, what they may do now, the files they added, the retaliation check-ins, sealing their name on an anonymous grievance or putting it under the signed-in account, how they are told, their data-rights requests, and the thread with the office (issues #846, #848, #850, #868, #870, #872, #874, #876, #878, #880, #892; Q238-Q240, Q249-Q255, Q261). Texts keep their own language. --}}
@inject('citizenChannels', 'App\Actions\Citizen\CitizenChannels')
<x-citizen.layout :title="__('track.title')">
    <div class="wrap narrow">
        <form class="leave" method="post" action="{{ route('citizen.track.leave') }}">
            @csrf
            <button class="button button-quiet" type="submit"><x-citizen.icon name="leave" /> {{ __('track.leave') }}</button>
            <span class="hint">{{ __('track.leave_text') }}</span>
        </form>
        @if ($warning)
            <p class="notice notice-warn" role="alert" data-track="failed-since-open">{{ __('api.receipt.failed_since_open') }}</p>
        @endif
        @foreach ($cases as $case)
            <section class="case" id="case-{{ $case['id'] }}" data-stage="{{ $case['stage'] }}">
                {{-- The case's header card with the path of public stages (design refresh, issue #988); an appeal sits between the decision and the close. --}}
                @php($path = $case['stage'] === 'appeal' ? ['received', 'initial_review', 'being_looked_into', 'decision_made', 'appeal', 'closed'] : ['received', 'initial_review', 'being_looked_into', 'decision_made', 'closed'])
                @php($reached = array_search($case['stage'], $path, true))
                <div class="case-head">
                    <span class="case-head-art"><x-citizen.spot name="follow" /></span>
                    <p class="eyebrow">{{ __('track.eyebrow') }}</p>
                    <h1>{{ __('track.reference', ['reference' => $case['reference']]) }}</h1>
                    <div class="stage">
                        <p class="stage-name">{{ __('track.stage.'.$case['stage']) }}</p>
                        <p>{{ __('track.stage.'.$case['stage'].'_text') }}</p>
                        @if ($case['note'] !== null)
                            <p class="stage-note" data-case="note">{{ __('track.note.'.$case['note']) }}</p>
                        @endif
                        @if ($case['closure'] !== null)
                            <p class="stage-note" data-case="closure">{{ __('track.closure.'.$case['closure']) }}</p>
                        @endif
                        <p class="hint">{{ __('track.stage_since', ['date' => $case['since']]) }}</p>
                    </div>
                    <ol class="stage-path" aria-label="{{ __('track.path') }}">
                        @foreach ($path as $index => $step)
                            <li aria-current="{{ $step === $case['stage'] ? 'step' : 'false' }}" @class(['done' => $reached !== false && $index < $reached, 'now' => $step === $case['stage']])><span class="stage-dot" aria-hidden="true"></span>{{ __('track.stage.'.$step) }}</li>
                        @endforeach
                    </ol>
                </div>
                @if ($case['expected_by'] !== null)
                    <p data-case="expected-by">{{ __('track.expected_by', ['date' => $case['expected_by']]) }}</p>
                @endif
                @if ($case['office'] !== null)
                    <p data-case="office">{{ __('track.office') }} <span lang="{{ $case['office']['name_lang'] }}">{{ $case['office']['name'] }}</span></p>
                    @if ($case['office']['official_excluded'])
                        <p class="hint" data-case="excluded">{{ __('track.office_excluded') }}</p>
                    @endif
                @endif
                @if ($case['interim'] !== null)
                    <div class="notice notice-info" data-case="interim">
                        <p>{{ __('track.interim', ['date' => $case['interim']['new_date']]) }}</p>
                        <p lang="{{ $case['interim']['language'] }}">{{ $case['interim']['explanation'] }}</p>
                    </div>
                @endif
                @if ($case['pauses'] !== [])
                    <div class="notice notice-info pauses" data-case="pauses">
                        <p><strong>{{ __('track.pauses.title') }}</strong></p>
                        <ul>
                            @foreach ($case['pauses'] as $pause)
                                <li data-pause="{{ $pause['to'] === null ? 'ongoing' : 'ended' }}">
                                    {{ $pause['to'] === null ? __('track.pauses.since', ['from' => $pause['from']]) : __('track.pauses.between', ['from' => $pause['from'], 'to' => $pause['to']]) }}
                                    {{ __($pause['note']) }}
                                </li>
                            @endforeach
                        </ul>
                        <p class="hint">{{ __('track.pauses.hint') }}</p>
                    </div>
                @endif
                @if ($case['hearings'] !== [])
                    <div class="hearings" data-case="hearings">
                        <h2>{{ __('track.hearings.title') }}</h2>
                        <ol class="hearing-list">
                            @foreach ($case['hearings'] as $hearing)
                                <li data-hearing="{{ $hearing['status'] }}">
                                    <p><strong>{{ $hearing['on'] }}</strong> · {{ __('track.hearings.status.'.$hearing['status']) }}</p>
                                    @if ($hearing['place'] !== null)
                                        <p>{{ __('track.hearings.place', ['place' => $hearing['place']]) }}</p>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                        <p class="hint">{{ __('track.hearings.hint') }}</p>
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
                @if ($case['letters'] !== [])
                    <div class="letters" data-case="letters">
                        <h2>{{ __('track.letters.title') }}</h2>
                        <ol class="letter-list">
                            @foreach ($case['letters'] as $letter)
                                <li data-letter="{{ $letter['current'] ? 'current' : 'replaced' }}">
                                    <p><strong>{{ __('track.letters.kind.'.$letter['kind']) }}</strong></p>
                                    <p>{{ __('track.letters.issued', ['date' => $letter['issued'], 'language' => $letter['language']]) }}</p>
                                    <p class="hint">{{ __('track.letters.code', ['code' => $letter['code']]) }}</p>
                                    @if (! $letter['current'])
                                        <p class="hint" data-letter="replaced-note">{{ __('track.letters.replaced') }}</p>
                                    @endif
                                    @if ($letter['kept'])
                                        <a class="button button-quiet" href="{{ route('citizen.track.letter', ['case' => $case['id'], 'letter' => $letter['id']]) }}" hreflang="{{ $letter['locale'] }}" type="application/pdf" download>{{ __('track.letters.download') }}</a>
                                    @else
                                        <p class="hint" data-letter="cleared">{{ __('track.letters.cleared') }}</p>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                        <p class="hint">{{ __('track.letters.hint') }}</p>
                    </div>
                @endif
                @php($choices = $case['choices'])
                @php($done = session(\App\Http\Controllers\Citizen\TrackedCaseActions::DONE))
                @if ($done === 'rate-'.$case['id'])
                    <p class="notice notice-ok" role="status" data-choice="rated">{{ __('track.rate.done') }}</p>
                @elseif ($done === 'appeal_unlocked-'.$case['id'])
                    <p class="notice notice-info" role="status" data-choice="appeal-unlocked">{{ __('track.rate.done_poor') }}</p>
                @elseif ($done === 'appeal-'.$case['id'])
                    <p class="notice notice-ok" role="status" data-choice="appealed">{{ __('track.appeal.done') }}</p>
                @elseif ($done === 'withdraw-'.$case['id'])
                    <p class="notice notice-ok" role="status" data-choice="withdrawn">{{ __('track.withdraw.done') }}</p>
                @endif
                {{-- A choice the case no longer takes has no form left to show its error next to. --}}
                @foreach (['rate' => $choices['rate'] !== null, 'appeal' => $choices['appeal'] !== null, 'withdraw' => $choices['withdraw']] as $choice => $shown)
                    @if (! $shown && $errors->has($choice.'-'.$case['id']))
                        <p class="notice notice-warn" role="alert" data-choice="error">{{ $errors->first($choice.'-'.$case['id']) }}</p>
                    @endif
                @endforeach
                @if ($choices['score'] !== null)
                    <p data-choice="score">{{ __('track.rate.given', ['score' => $choices['score']]) }}</p>
                @endif
                @if ($choices['rate'] !== null)
                    @php($field = 'rate-'.$case['id'])
                    @php($refill = old('form') === $field)
                    <form class="form choice" method="post" action="{{ route('citizen.track.rate', ['case' => $case['id']]) }}" data-choice="rate">
                        @csrf
                        @include('citizen.form-key')
                        <h2>{{ __('track.rate.title') }}</h2>
                        <p class="hint">{{ __('track.rate.until', ['date' => $choices['rate']]) }}</p>
                        <fieldset class="field">
                            <legend>{{ __('track.rate.question') }}</legend>
                            <div class="options">
                                @foreach ([1, 2, 3, 4, 5] as $score)
                                    <label class="option"><input type="radio" name="score" value="{{ $score }}" required @checked($refill && (int) old('score') === $score)> {{ __('track.rate.score.'.$score) }}</label>
                                @endforeach
                            </div>
                            <p class="hint">{{ __('track.rate.poor_hint') }}</p>
                        </fieldset>
                        <div class="field">
                            <label for="{{ $field }}-comment">{{ __('track.rate.comment') }}</label>
                            <textarea id="{{ $field }}-comment" name="comment" rows="4" maxlength="{{ $commentMax }}">{{ $refill ? old('comment') : '' }}</textarea>
                        </div>
                        @error($field)
                            <p class="error" id="{{ $field }}-error" role="alert">{{ $message }}</p>
                        @enderror
                        <button class="button" type="submit">{{ __('track.rate.send') }}</button>
                    </form>
                @endif
                @if ($choices['appeal'] !== null)
                    @php($field = 'appeal-'.$case['id'])
                    @php($refill = old('form') === $field)
                    <form class="form choice" method="post" action="{{ route('citizen.track.appeal', ['case' => $case['id']]) }}" data-choice="appeal">
                        @csrf
                        @include('citizen.form-key')
                        <h2>{{ __('track.appeal.title') }}</h2>
                        <p>{{ __('track.appeal.lead') }}</p>
                        <p class="hint">{{ __('track.appeal.until', ['date' => $choices['appeal']]) }}</p>
                        <fieldset class="field">
                            <legend>{{ __('track.appeal.grounds') }}</legend>
                            <div class="options options-column">
                                @foreach ($grounds as $code)
                                    <label class="option"><input type="radio" name="grounds_code" value="{{ $code }}" required @checked($refill && old('grounds_code') === $code)> {{ __('track.appeal.grounds.'.$code) }}</label>
                                @endforeach
                            </div>
                        </fieldset>
                        <div class="field">
                            <label for="{{ $field }}-grounds">{{ __('track.appeal.explain') }}</label>
                            <textarea id="{{ $field }}-grounds" name="grounds" rows="5" maxlength="{{ $groundsMax }}">{{ $refill ? old('grounds') : '' }}</textarea>
                        </div>
                        @error($field)
                            <p class="error" id="{{ $field }}-error" role="alert">{{ $message }}</p>
                        @enderror
                        <button class="button" type="submit">{{ __('track.appeal.send') }}</button>
                    </form>
                @endif
                @php($files = $case['files'])
                @php($field = 'file-'.$case['id'])
                <div class="files" id="files-{{ $case['id'] }}" data-case="files">
                    <h2>{{ __('track.files.title') }}</h2>
                    @if (session(\App\Http\Controllers\Citizen\TrackedCaseEvidence::ADDED) === $case['id'])
                        <p class="notice notice-ok" role="status" data-files="added">{{ __('track.files.added') }}</p>
                    @endif
                    <p data-files="count">{{ __('track.files.count', ['added' => $files['added'], 'cap' => $files['cap']]) }}</p>
                    @if (! $files['open'])
                        <p class="hint" data-files="closed">{{ __('track.files.closed') }}</p>
                    @elseif ($files['added'] >= $files['cap'])
                        <p class="hint" data-files="full">{{ __('api.evidence.too_many') }}</p>
                    @else
                        <form class="form" method="post" enctype="multipart/form-data" action="{{ route('citizen.track.evidence', ['case' => $case['id']]) }}" data-files="add" data-upload data-resumable="{{ route('citizen.track.uploads', ['case' => $case['id']]) }}" data-waiting="{{ __('site.outbox.file_waiting') }}">
                            @csrf
                            @include('citizen.form-key')
                            <div class="field">
                                <label for="{{ $field }}">{{ __('track.files.label') }}</label>
                                <input id="{{ $field }}" type="file" name="file" required aria-describedby="{{ $field }}-hint{{ $errors->has($field) ? ' '.$field.'-error' : '' }}"@if ($errors->has($field)) aria-invalid="true"@endif>
                                <p class="hint" id="{{ $field }}-hint">{{ __('track.files.hint', ['mb' => $fileMb, 'cap' => $files['cap']]) }}</p>
                                @error($field)
                                    <p class="error" id="{{ $field }}-error" role="alert">{{ $message }}</p>
                                @enderror
                            </div>
                            <p class="notice notice-info" data-files="photos">{{ __('track.files.photos') }}</p>
                            <button class="button" type="submit">{{ __('track.files.send') }}</button>
                        </form>
                    @endif
                    @if ((! $files['open'] || $files['added'] >= $files['cap']) && $errors->has($field))
                        <p class="notice notice-warn" role="alert" data-files="error">{{ $errors->first($field) }}</p>
                    @endif
                    {{-- A voice note (ADR-0038; issue #971): a file field anyone can use, and a recorder the script shows where the browser can record. --}}
                    @php($voice = \App\Http\Controllers\Citizen\TrackedCaseEvidence::field($case['id'], \App\Domain\Evidence\EvidenceKind::VoiceNote))
                    @if ($voiceNotes && $files['open'] && $files['added'] < $files['cap'])
                        <form class="form voice" method="post" enctype="multipart/form-data" action="{{ route('citizen.track.evidence', ['case' => $case['id']]) }}" data-files="voice" data-upload data-resumable="{{ route('citizen.track.uploads', ['case' => $case['id']]) }}" data-waiting="{{ __('site.outbox.file_waiting') }}">
                            @csrf
                            @include('citizen.form-key')
                            <input type="hidden" name="kind" value="voice_note">
                            <h3>{{ __('track.voice.title') }}</h3>
                            <p class="notice notice-warn" data-voice="warning">{{ __('track.voice.warning') }}</p>
                            <div class="field">
                                <label class="option"><input type="checkbox" name="understood" value="1" required data-voice="understood"> {{ __('track.voice.understood') }}</label>
                            </div>
                            <div class="recorder" hidden data-recorder data-seconds="{{ $voiceSeconds }}" data-record="{{ __('track.voice.record') }}" data-stop="{{ __('track.voice.stop') }}" data-again="{{ __('track.voice.again') }}" data-recording="{{ __('track.voice.recording') }}" data-recorded="{{ __('track.voice.recorded') }}" data-limit="{{ __('track.voice.limit') }}" data-denied="{{ __('track.voice.denied') }}" data-tick="{{ __('track.voice.understood_needed') }}">
                                <button class="button button-quiet" type="button" data-recorder-action>{{ __('track.voice.record') }}</button>
                                <span class="recorder-time" data-recorder-time>0:00</span>
                                <audio controls preload="none" hidden data-recorder-play></audio>
                                <p class="hint" role="status" data-recorder-status></p>
                            </div>
                            <div class="field">
                                <label for="{{ $voice }}-file">{{ __('track.voice.label') }}</label>
                                <input id="{{ $voice }}-file" type="file" name="file" accept="audio/*" required aria-describedby="{{ $voice }}-hint{{ $errors->has($voice) ? ' '.$voice.'-error' : '' }}"@if ($errors->has($voice)) aria-invalid="true"@endif>
                                <p class="hint" id="{{ $voice }}-hint">{{ __('track.voice.hint', ['minutes' => $voiceMinutes, 'mb' => $fileMb]) }}</p>
                                @error($voice)
                                    <p class="error" id="{{ $voice }}-error" role="alert">{{ $message }}</p>
                                @enderror
                            </div>
                            <button class="button" type="submit">{{ __('track.voice.send') }}</button>
                        </form>
                    @elseif ($errors->has($voice))
                        <p class="notice notice-warn" role="alert" data-voice="error">{{ $errors->first($voice) }}</p>
                    @endif
                </div>
                @php($checkins = $case['checkins'])
                @if ($checkins['until'] !== null || $checkins['list'] !== [])
                    <div class="checkins" id="checkins-{{ $case['id'] }}" data-case="checkins">
                        <h2>{{ __('track.checkins.title') }}</h2>
                        @php($done = session(\App\Http\Controllers\Citizen\TrackedCaseCheckins::DONE))
                        @if ($done === 'chosen-'.$case['id'])
                            <p class="notice notice-ok" role="status" data-checkins="chosen">{{ __('track.checkins.chosen') }}</p>
                        @elseif ($done === 'answered-'.$case['id'])
                            <p class="notice notice-ok" role="status" data-checkins="answered">{{ __('track.checkins.thanks') }}</p>
                        @elseif ($done === 'reported-'.$case['id'])
                            <p class="notice notice-info" role="status" data-checkins="reported">{{ __('track.checkins.reported') }}</p>
                        @endif
                        @error('checkins-'.$case['id'])
                            <p class="notice notice-warn" role="alert" data-checkins="error">{{ $message }}</p>
                        @enderror
                        @if ($checkins['until'] !== null)
                            <form class="form" method="post" action="{{ route('citizen.track.checkins', ['case' => $case['id']]) }}" data-checkins="offer">
                                @csrf
                                <p>{{ __('track.checkins.offer') }}</p>
                                <p class="hint">{{ __('track.checkins.offer_until', ['date' => $checkins['until']]) }}</p>
                                <button class="button" type="submit">{{ __('track.checkins.choose') }}</button>
                            </form>
                        @else
                            <ol class="checkin-list">
                                @foreach ($checkins['list'] as $checkin)
                                    @php($field = 'checkin-'.$case['id'].'-'.$checkin['after'])
                                    <li data-checkin="{{ $checkin['after'] }}">
                                        <p class="checkin-when"><strong>{{ __('track.checkins.after', ['days' => $checkin['after']]) }}</strong> · {{ __('track.checkins.due', ['date' => $checkin['due']]) }}</p>
                                        @if ($checkin['answer'] === 'no')
                                            <p data-checkin-answer="no">{{ __('track.checkins.answered_no', ['date' => $checkin['answered']]) }}</p>
                                        @elseif ($checkin['answer'] === 'yes')
                                            <p data-checkin-answer="yes">{{ __('track.checkins.answered_yes', ['date' => $checkin['answered']]) }}</p>
                                            @if ($checkin['follow_up'] !== null)
                                                <p data-checkin="follow-up">{{ __('track.checkins.follow_up', ['reference' => $checkin['follow_up']]) }}</p>
                                            @endif
                                        @elseif ($checkin['open'])
                                            @php($refill = old('form') === $field)
                                            <form class="form" method="post" action="{{ route('citizen.track.checkin', ['case' => $case['id'], 'after' => $checkin['after']]) }}" data-checkin-form="{{ $checkin['after'] }}">
                                                @csrf
                                                @include('citizen.form-key')
                                                <fieldset class="field">
                                                    <legend>{{ __('track.checkins.question') }}</legend>
                                                    <div class="options">
                                                        <label class="option"><input type="radio" name="answer" value="no" required @checked($refill && old('answer') === 'no')> {{ __('track.checkins.no') }}</label>
                                                        <label class="option"><input type="radio" name="answer" value="yes" @checked($refill && old('answer') === 'yes')> {{ __('track.checkins.yes') }}</label>
                                                    </div>
                                                </fieldset>
                                                <div class="field">
                                                    <label for="{{ $field }}-what">{{ __('track.checkins.what') }}</label>
                                                    <textarea id="{{ $field }}-what" name="description" rows="5" maxlength="{{ $groundsMax }}" aria-describedby="{{ $field }}-hint">{{ $refill ? old('description') : '' }}</textarea>
                                                    <p class="hint" id="{{ $field }}-hint">{{ __('track.checkins.what_hint', ['min' => $checkinMin]) }}</p>
                                                </div>
                                                @error($field)
                                                    <p class="error" id="{{ $field }}-error" role="alert">{{ $message }}</p>
                                                @enderror
                                                <p class="notice notice-info" data-checkin="safety">{{ __('track.checkins.safety') }} <a href="{{ route('citizen.emergency') }}">{{ __('site.emergency_link') }}</a></p>
                                                <button class="button" type="submit">{{ __('track.checkins.send') }}</button>
                                            </form>
                                        @else
                                            <p class="hint" data-checkin="not-yet">{{ __('track.checkins.not_yet') }}</p>
                                        @endif
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </div>
                @endif
                @php($field = 'identity-'.$case['id'])
                @php($sealed = session(\App\Http\Controllers\Citizen\TrackedCaseIdentity::SEALED) === $case['id'])
                @php($accountAdded = session(\App\Http\Controllers\Citizen\TrackedCaseAccount::ADDED) === $case['id'])
                @if ($case['identity']['open'] || $sealed || $accountAdded || $errors->has($field))
                    @php($refill = old('form') === $field)
                    <div class="identity" id="{{ $field }}" data-case="identity">
                        <h2>{{ __('track.identity.title') }}</h2>
                        @if ($sealed)
                            <p class="notice notice-ok" role="status" data-identity="sealed">{{ __('track.identity.sealed') }}</p>
                        @endif
                        @if ($accountAdded)
                            <p class="notice notice-ok" role="status" data-identity="account-added">{{ __('track.identity.account_added') }} <a href="{{ route('citizen.account') }}">{{ __('filing.receipt.account_link') }}</a></p>
                        @endif
                        @if (! $case['identity']['open'])
                            @error($field)
                                <p class="notice notice-warn" role="alert" data-identity="error">{{ $message }}</p>
                            @enderror
                        @else
                            @if ($signedIn)
                                <div class="identity-account" data-identity="account">
                                    <p>{{ __('track.identity.account_lead') }}</p>
                                    <form class="form" method="post" action="{{ route('citizen.track.account', ['case' => $case['id']]) }}" data-identity="account-form">
                                        @csrf
                                        @include('citizen.form-key')
                                        <div class="field">
                                            <p class="notice notice-warn">{{ __('track.identity.one_way') }}</p>
                                            <label class="option"><input type="checkbox" name="understood" value="1" required> {{ __('track.identity.account_understood') }}</label>
                                        </div>
                                        @if (old('form') === $field.'-account')
                                            @error($field)
                                                <p class="error" role="alert">{{ $message }}</p>
                                            @enderror
                                        @endif
                                        <button class="button" type="submit">{{ __('track.identity.account_send') }}</button>
                                    </form>
                                    <p class="hint">{{ __('track.identity.account_or') }}</p>
                                </div>
                            @elseif ($citizenChannels->signInOffered())
                                <p class="hint" data-identity="sign-in">{{ __('track.identity.sign_in_hint') }} <a href="{{ route('citizen.sign-in') }}">{{ __('filing.how.sign_in_link') }}</a></p>
                            @endif
                            <p>{{ __('track.identity.lead') }}</p>
                            <form class="form" method="post" action="{{ route('citizen.track.identity', ['case' => $case['id']]) }}" data-identity="form">
                                @csrf
                                @include('citizen.form-key')
                                <div class="field">
                                    <label for="{{ $field }}-name">{{ __('filing.how.name') }}</label>
                                    <input id="{{ $field }}-name" name="name" type="text" maxlength="{{ \App\Domain\Intake\ConfidentialIdentity::NAME_MAX }}" autocomplete="name" required value="{{ $refill ? old('name') : '' }}">
                                </div>
                                @if ($case['identity']['representative'])
                                    <div class="field" data-identity="represented">
                                        <label for="{{ $field }}-represented">{{ __('track.identity.represented') }}</label>
                                        <input id="{{ $field }}-represented" name="represented" type="text" maxlength="{{ \App\Domain\Intake\ConfidentialIdentity::NAME_MAX }}" autocomplete="off" required value="{{ $refill ? old('represented') : '' }}">
                                    </div>
                                @endif
                                @php($contactChannels = $citizenChannels->contactChannels())
                                @php($emailOnly = $contactChannels === ['email'])
                                <fieldset class="field" data-identity="contact-channel">
                                    <legend>{{ __('track.identity.contact_channel') }}</legend>
                                    <p class="hint">{{ __('track.identity.contact_hint') }}</p>
                                    @if ($emailOnly)
                                        <input type="hidden" name="contact_channel" value="email">
                                    @else
                                        @php($channel = $refill ? old('contact_channel', $contactChannels[0]) : $contactChannels[0])
                                        <div class="options">
                                            @foreach ($contactChannels as $option)
                                                <label class="option"><input type="radio" name="contact_channel" value="{{ $option }}" @checked($channel === $option)> {{ __('filing.how.contact.'.$option) }}</label>
                                            @endforeach
                                        </div>
                                    @endif
                                </fieldset>
                                <div class="field">
                                    <label for="{{ $field }}-contact">{{ __($emailOnly ? 'filing.how.contact_email' : 'filing.how.contact') }}</label>
                                    <input id="{{ $field }}-contact" name="contact" type="{{ $emailOnly ? 'email' : 'text' }}" maxlength="254" autocomplete="off" inputmode="email" value="{{ $refill ? old('contact') : '' }}">
                                </div>
                                <div class="field">
                                    <p class="notice notice-warn" data-identity="one-way">{{ __('track.identity.one_way') }}</p>
                                    <label class="option"><input type="checkbox" name="understood" value="1" required> {{ __('track.identity.understood') }}</label>
                                </div>
                                @if (old('form') !== $field.'-account')
                                    @error($field)
                                        <p class="error" id="{{ $field }}-error" role="alert">{{ $message }}</p>
                                    @enderror
                                @endif
                                <button class="button" type="submit">{{ __('track.identity.send') }}</button>
                            </form>
                        @endif
                    </div>
                @endif
                @php($notices = $case['notices'])
                @php($offered = array_values(array_intersect($webChannels, $notices['available'])))
                @php($field = 'notices-'.$case['id'])
                <div class="notices" id="notices-{{ $case['id'] }}" data-case="notices">
                    <h2>{{ __('track.notices.title') }}</h2>
                    @if (session(\App\Http\Controllers\Citizen\TrackedCaseNotices::SAVED) === $case['id'])
                        <p class="notice notice-ok" role="status" data-notices="saved">{{ __('track.notices.saved') }}</p>
                    @endif
                    @if ($offered === [])
                        <p data-notices="none">{{ __('track.notices.none') }}</p>
                    @else
                        <form class="form" method="post" action="{{ route('citizen.track.notices', ['case' => $case['id']]) }}" data-notices="form">
                            @csrf
                            <fieldset class="field">
                                <legend>{{ __('track.notices.how') }}</legend>
                                <div class="options">
                                    @foreach ($offered as $channel)
                                        <label class="option"><input type="checkbox" name="channels[]" value="{{ $channel }}" @checked(in_array($channel, $notices['channels'], true))> {{ __('track.notices.'.$channel) }}</label>
                                    @endforeach
                                </div>
                                <p class="hint">{{ __('track.notices.how_hint') }}</p>
                            </fieldset>
                            <div class="field">
                                <label class="option"><input type="checkbox" name="discreet" value="1" @checked($notices['discreet'])> {{ __('track.notices.discreet') }}</label>
                                <p class="hint">{{ __('track.notices.discreet_hint') }}</p>
                            </div>
                            @error($field)
                                <p class="error" id="{{ $field }}-error" role="alert">{{ $message }}</p>
                            @enderror
                            <button class="button" type="submit">{{ __('track.notices.save') }}</button>
                        </form>
                    @endif
                </div>
                @php($rights = $case['rights'])
                @php($field = 'rights-'.$case['id'])
                @php($refill = old('form') === $field)
                <div class="rights" id="{{ $field }}" data-case="rights">
                    <h2>{{ __('track.rights.title') }}</h2>
                    <p>{{ __('track.rights.lead') }}</p>
                    @if (session(\App\Http\Controllers\Citizen\TrackedCaseDataRights::SENT) === $case['id'])
                        <p class="notice notice-ok" role="status" data-rights="sent">{{ __('track.rights.sent') }}</p>
                    @endif
                    @if ($rights['list'] !== [])
                        <ol class="rights-list">
                            @foreach ($rights['list'] as $asked)
                                <li data-rights="request">
                                    <p><strong>{{ __('track.rights.received', ['date' => $asked['received']]) }}</strong></p>
                                    <p>{{ implode(', ', array_map(fn (string $right): string => __('track.rights.right.'.$right), $asked['rights'])) }}</p>
                                    @if ($asked['closed'] === null)
                                        <p class="hint" data-rights="due">{{ __('track.rights.due', ['date' => $asked['due']]) }}</p>
                                    @else
                                        <p data-rights="closed">{{ __('track.rights.closed', ['date' => $asked['closed']]) }}@if ($asked['outcome'] !== null) {{ __('track.rights.outcome.'.$asked['outcome']) }}@endif</p>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    @endif
                    @if ($rights['open'])
                        <p class="hint" data-rights="waiting">{{ __('track.rights.waiting') }}</p>
                        @error($field)
                            <p class="notice notice-warn" role="alert" data-rights="error">{{ $message }}</p>
                        @enderror
                    @else
                        <form class="form" method="post" action="{{ route('citizen.track.data-rights', ['case' => $case['id']]) }}" data-rights="form">
                            @csrf
                            @include('citizen.form-key')
                            <fieldset class="field">
                                <legend>{{ __('track.rights.which') }}</legend>
                                <div class="options">
                                    @foreach ($rightKinds as $right)
                                        <label class="option"><input type="checkbox" name="rights[]" value="{{ $right }}" @checked($refill && in_array($right, (array) old('rights', []), true))> {{ __('track.rights.right.'.$right) }}</label>
                                    @endforeach
                                </div>
                            </fieldset>
                            <div class="field">
                                <label for="{{ $field }}-summary">{{ __('track.rights.summary') }}</label>
                                <p class="hint" id="{{ $field }}-hint">{{ __('track.rights.summary_hint', ['min' => $rightsMin, 'max' => $rightsMax]) }}</p>
                                <textarea id="{{ $field }}-summary" name="summary" rows="4" maxlength="{{ $rightsMax }}" aria-describedby="{{ $field }}-hint{{ $errors->has($field) ? ' '.$field.'-error' : '' }}"@if ($errors->has($field)) aria-invalid="true"@endif>{{ $refill ? old('summary') : '' }}</textarea>
                            </div>
                            @error($field)
                                <p class="error" id="{{ $field }}-error" role="alert">{{ $message }}</p>
                            @enderror
                            <p class="hint">{{ __('track.rights.reply') }}</p>
                            <button class="button" type="submit">{{ __('track.rights.send') }}</button>
                        </form>
                    @endif
                </div>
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
                            @include('citizen.form-key')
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
                        @include('citizen.form-key')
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
                    @if ($choices['withdraw'])
                        @php($field = 'withdraw-'.$case['id'])
                        <details class="withdraw" data-choice="withdraw"{{ $errors->has($field) ? ' open' : '' }}>
                            <summary>{{ __('track.withdraw.title') }}</summary>
                            <form class="form" method="post" action="{{ route('citizen.track.withdraw', ['case' => $case['id']]) }}">
                                @csrf
                                @include('citizen.form-key')
                                <p>{{ __('track.withdraw.text') }}</p>
                                <p class="notice notice-info" data-choice="pressure">{{ __('track.withdraw.pressure') }} <a href="{{ route('citizen.emergency') }}">{{ __('site.emergency_link') }}</a></p>
                                <label class="option"><input type="checkbox" name="confirm" value="1" required> {{ __('track.withdraw.confirm') }}</label>
                                @error($field)
                                    <p class="error" id="{{ $field }}-error" role="alert">{{ $message }}</p>
                                @enderror
                                <button class="button button-danger" type="submit">{{ __('track.withdraw.send') }}</button>
                            </form>
                        </details>
                    @endif
                </div>
            </section>
        @endforeach
    </div>
</x-citizen.layout>
