{{-- Screen A09: which official at the chosen office, or "I don't know the name" with an optional hint (ADR-0035; issue #950). Officials are only those an administrator listed for filers. --}}
<x-citizen.layout :title="__('filing.official.title')" :band="true">
    <div class="wrap narrow">
        <x-citizen.steps current="where" />
        <h1>{{ __('filing.official.title') }}</h1>
        <dl class="facts">
            <dt>{{ __('filing.who.office') }}</dt>
            <dd lang="{{ $office['lang'] }}" data-filing="official-office">{{ $office['name'] }}</dd>
        </dl>
        <p>{{ __('filing.official.lead') }}</p>
        <p class="notice notice-info" data-filing="official-excluded">{{ __('filing.official.excluded') }}</p>
        @php
            $picked = old('official', $chosen);
        @endphp
        <form class="form" method="post" action="{{ route('citizen.filing.official.save') }}">
            @csrf
            <fieldset class="field">
                <legend>{{ __('filing.official.label') }}</legend>
                <div class="options">
                    @foreach ($officials as $option)
                        <label class="option" data-filing="official-option"><input type="radio" name="official" value="{{ $option['id'] }}" @checked($picked === $option['id'])> {{ $option['name'] }}, <span lang="{{ $option['title_lang'] }}">{{ $option['title'] }}</span></label>
                    @endforeach
                    <label class="option" data-filing="official-unknown"><input type="radio" name="official" value="{{ \App\Http\Controllers\Citizen\FilingWizard::UNKNOWN_OFFICIAL }}" @checked($picked === \App\Http\Controllers\Citizen\FilingWizard::UNKNOWN_OFFICIAL)> {{ __('filing.official.unknown') }}</label>
                </div>
                @if ($officials === [])
                    <p class="hint" data-filing="official-none-listed">{{ __('filing.official.none_listed') }}</p>
                @endif
                @error('official')
                    <p class="error" role="alert">{{ $message }}</p>
                @enderror
            </fieldset>
            <div class="field">
                <label for="hint">{{ __('filing.official.hint') }}</label>
                <p class="hint" id="hint-hint">{{ __('filing.official.hint_hint', ['max' => $hintMax]) }}</p>
                <textarea id="hint" name="hint" rows="3" maxlength="{{ $hintMax }}" aria-describedby="hint-hint" aria-invalid="{{ $errors->has('hint') ? 'true' : 'false' }}">{{ old('hint', $draft['party_hint'] ?? '') }}</textarea>
                @error('hint')
                    <p class="error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <button class="button" type="submit">{{ __('filing.next') }}</button>
        </form>
        <p><a href="{{ route('citizen.filing.where') }}">{{ __('filing.back') }}</a></p>
    </div>
</x-citizen.layout>
