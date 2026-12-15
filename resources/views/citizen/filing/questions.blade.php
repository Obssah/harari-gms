{{-- Screen A08: the questions the category asks (issue #866; Q248). With no script, a question that waits for an earlier answer says which. --}}
<x-citizen.layout :title="__('filing.questions.title')" :band="true">
    <div class="wrap narrow">
        <x-citizen.steps current="kind" />
        <h1>{{ __('filing.questions.title') }}</h1>
        @if ($category !== null)
            <p data-filing="category">{{ __('filing.kind.category') }}: <b lang="{{ $category['lang'] }}">{{ $category['name'] }}</b></p>
        @endif
        <p>{{ __('filing.questions.lead') }}</p>
        @error('answers')
            <p class="notice notice-danger" role="alert" data-filing="error">{{ $message }}</p>
        @enderror
        <form class="form" method="post" action="{{ route('citizen.filing.questions.save') }}">
            @csrf
            @foreach ($questions as $question)
                @php
                    $key = $question['key'];
                    $id = 'q-'.$key;
                    $given = $answers[$key] ?? null;
                    $value = old('answers.'.$key, is_bool($given) ? ($given ? 'yes' : 'no') : $given);
                    $invalid = $errors->has('answers.'.$key) ? 'true' : 'false';
                    $condition = $question['condition'];
                @endphp
                <fieldset class="field question" data-question="{{ $key }}" data-type="{{ $question['type'] }}">
                    <legend lang="{{ $question['label_lang'] }}">{{ $question['label'] }} @if (! $question['required']) <span class="hint">{{ __('filing.questions.optional') }}</span> @endif</legend>
                    @if ($condition !== null)
                        <p class="hint question-condition" data-question-condition="{{ $condition['field'] }}">{{ __('filing.questions.only_if', [
                            'question' => $condition['question'],
                            'answer' => $condition['answer'] ?? (($condition['equals'] === true) ? __('filing.questions.yes') : __('filing.questions.no')),
                        ]) }}</p>
                    @endif
                    @if ($question['help'] !== null)
                        <p class="hint" id="{{ $id }}-help" lang="{{ $question['help_lang'] }}">{{ $question['help'] }}</p>
                    @endif
                    @switch($question['type'])
                        @case('choice')
                            <div class="options options-column">
                                @foreach ($question['options'] as $option)
                                    <label class="option option-wide">
                                        <input type="radio" name="answers[{{ $key }}]" value="{{ $option['key'] }}" @checked($value === $option['key'])> <span lang="{{ $option['lang'] }}">{{ $option['label'] }}</span>
                                    </label>
                                @endforeach
                                @if (! $question['required'])
                                    <label class="option option-wide">
                                        <input type="radio" name="answers[{{ $key }}]" value="" @checked($value === null || $value === '')> {{ __('filing.questions.skip') }}
                                    </label>
                                @endif
                            </div>
                            @break
                        @case('yes_no')
                            <div class="options">
                                <label class="option"><input type="radio" name="answers[{{ $key }}]" value="yes" @checked($value === 'yes')> {{ __('filing.questions.yes') }}</label>
                                <label class="option"><input type="radio" name="answers[{{ $key }}]" value="no" @checked($value === 'no')> {{ __('filing.questions.no') }}</label>
                                @if (! $question['required'])
                                    <label class="option"><input type="radio" name="answers[{{ $key }}]" value="" @checked($value === null || $value === '')> {{ __('filing.questions.skip') }}</label>
                                @endif
                            </div>
                            @break
                        @case('date')
                            @php
                                $parts = $dates[$key] ?? ['day' => null, 'month' => null, 'year' => null];
                            @endphp
                            <p class="hint">{{ __('filing.questions.date_hint') }}</p>
                            <div class="date-row">
                                <div class="field">
                                    <label for="{{ $id }}-day">{{ __('filing.where.day') }}</label>
                                    <select id="{{ $id }}-day" name="answers[{{ $key }}][day]" aria-invalid="{{ $invalid }}">
                                        <option value="">–</option>
                                        @foreach (range(1, 30) as $option)
                                            <option value="{{ $option }}"{{ (int) old('answers.'.$key.'.day', $parts['day']) === $option ? ' selected' : '' }}>{{ $option }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="{{ $id }}-month">{{ __('filing.where.month') }}</label>
                                    <select id="{{ $id }}-month" name="answers[{{ $key }}][month]" aria-invalid="{{ $invalid }}">
                                        <option value="">–</option>
                                        @foreach (range(1, 13) as $option)
                                            <option value="{{ $option }}"{{ (int) old('answers.'.$key.'.month', $parts['month']) === $option ? ' selected' : '' }}>{{ __('common.month.ec.'.$option) }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="{{ $id }}-year">{{ __('filing.where.year') }}</label>
                                    <select id="{{ $id }}-year" name="answers[{{ $key }}][year]" aria-invalid="{{ $invalid }}">
                                        <option value="">–</option>
                                        @foreach ($years as $option)
                                            <option value="{{ $option }}"{{ (int) old('answers.'.$key.'.year', $parts['year']) === $option ? ' selected' : '' }}>{{ $option }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            @break
                        @case('office')
                            <label class="visually-hidden" for="{{ $id }}">{{ $question['label'] }}</label>
                            <select id="{{ $id }}" name="answers[{{ $key }}]" aria-invalid="{{ $invalid }}">
                                <option value="">{{ __('filing.questions.office_none') }}</option>
                                @foreach ($offices as $group)
                                    <optgroup label="{{ $group['name'] ?? __('filing.questions.regional_offices') }}">
                                        @foreach ($group['offices'] as $office)
                                            <option value="{{ $office['id'] }}" lang="{{ $office['lang'] }}"{{ $value === $office['id'] ? ' selected' : '' }}>{{ $office['name'] }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                            @break
                        @default
                            <label class="visually-hidden" for="{{ $id }}">{{ $question['label'] }}</label>
                            <textarea id="{{ $id }}" name="answers[{{ $key }}]" rows="3" maxlength="{{ \App\Actions\Citizen\FilingQuestions::TEXT_MAX }}" aria-invalid="{{ $invalid }}">{{ is_string($value) ? $value : '' }}</textarea>
                    @endswitch
                    @error('answers.'.$key)
                        <p class="error" role="alert">{{ $message }}</p>
                    @enderror
                </fieldset>
            @endforeach
            <button class="button" type="submit">{{ __('filing.next') }}</button>
        </form>
        <p><a href="{{ route('citizen.filing.kind') }}">{{ __('filing.back') }}</a></p>
    </div>
</x-citizen.layout>
