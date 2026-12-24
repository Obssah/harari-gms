{{-- Screen A11, the first step (ADR-0042; audit F4): what happened, in which language, and whether it is urgent (issue #862; Q246). --}}
<x-citizen.layout :title="__('filing.what.title')" :band="true">
    <div class="wrap narrow">
        <x-citizen.steps current="what" />
        <h1>{{ __('filing.what.title') }}</h1>
        <p>{{ __('filing.what.lead') }}</p>
        <ul class="prompts" data-filing="prompts">
            @foreach (['what', 'who', 'when', 'want'] as $prompt)
                <li>{{ __('filing.what.prompt.'.$prompt) }}</li>
            @endforeach
        </ul>
        <form class="form" method="post" action="{{ route('citizen.filing.what.save') }}">
            @csrf
            <div class="field">
                <label for="description">{{ __('filing.what.description') }}</label>
                <p class="hint" id="description-hint">{{ __('filing.what.description_hint', ['max' => number_format($max)]) }}</p>
                @if ($voiceNotes)
                    <p class="hint" data-filing="voice-later">{{ __('filing.what.voice_later', ['minutes' => $voiceMinutes]) }}</p>
                @endif
                <textarea id="description" name="description" rows="10" maxlength="{{ $max }}" required aria-describedby="description-hint" aria-invalid="{{ $errors->has('description') ? 'true' : 'false' }}">{{ old('description', $draft['description'] ?? '') }}</textarea>
                @error('description')
                    <p class="error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            @php
                $language = old('description_language', $draft['description_language'] ?? app()->getLocale());
            @endphp
            <fieldset class="field">
                <legend>{{ __('filing.what.language') }}</legend>
                <div class="options">
                    @foreach ($languages as $option)
                        <label class="option"><input type="radio" name="description_language" value="{{ $option }}" required @checked($language === $option)> <span lang="{{ $option === 'und' ? app()->getLocale() : $option }}">{{ __('filing.language.'.$option) }}</span></label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset class="field">
                <legend>{{ __('filing.what.urgent') }}</legend>
                <label class="option"><input type="checkbox" name="is_urgent" value="1" @checked((bool) old('is_urgent', $draft['is_urgent'] ?? false))> {{ __('filing.what.urgent_yes') }}</label>
                <p class="hint">{{ __('filing.what.urgent_hint') }} <a href="{{ route('citizen.emergency') }}">{{ __('site.emergency_link') }}</a></p>
            </fieldset>
            <button class="button" type="submit">{{ __('filing.next') }}</button>
        </form>
        <p><a href="{{ route('citizen.file') }}">{{ __('filing.back') }}</a></p>
    </div>
</x-citizen.layout>
