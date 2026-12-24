{{-- Screen A10: where and when, both optional (issue #864; Q247). The day is picked by the Ethiopian calendar. The office it is about, optional, opens the official step (A09; ADR-0035; issue #950). --}}
<x-citizen.layout :title="__('filing.where.title')" :band="true">
    <div class="wrap narrow">
        <x-citizen.steps current="where" />
        <h1>{{ __('filing.where.title') }}</h1>
        <p>{{ __('filing.where.lead') }}</p>
        {{-- How to be known is asked after this step, so a filer who has not chosen yet is told what a precise place or day can show. --}}
        @if (($draft['mode'] ?? null) === 'anonymous')
            <p class="notice notice-info" data-filing="where-anonymous">{{ __('filing.where.anonymous') }}</p>
        @elseif (! isset($draft['mode']))
            <p class="notice notice-info" data-filing="where-careful">{{ __('filing.where.careful') }}</p>
        @endif
        @php
            $chosen = old('place', $place);
        @endphp
        <form class="form" method="post" action="{{ route('citizen.filing.where.save') }}">
            @csrf
            <div class="field">
                <label for="place">{{ __('filing.where.place') }}</label>
                <p class="hint" id="place-hint">{{ __('filing.where.place_hint') }}</p>
                <select id="place" name="place" aria-describedby="place-hint" aria-invalid="{{ $errors->has('place') ? 'true' : 'false' }}">
                    <option value="">{{ __('filing.where.place_none') }}</option>
                    @foreach ($woredas as $woreda)
                        <optgroup label="{{ $woreda['name'] }}">
                            <option value="W:{{ $woreda['id'] }}" lang="{{ $woreda['lang'] }}"{{ $chosen === 'W:'.$woreda['id'] ? ' selected' : '' }}>{{ __('filing.where.whole_woreda', ['woreda' => $woreda['name']]) }}</option>
                            @foreach ($woreda['kebeles'] as $kebele)
                                <option value="K:{{ $kebele['id'] }}" lang="{{ $kebele['lang'] }}"{{ $chosen === 'K:'.$kebele['id'] ? ' selected' : '' }}>{{ $kebele['name'] }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                @error('place')
                    <p class="error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            @php
                $officeChosen = old('office', $office);
            @endphp
            <div class="field" data-filing="office">
                <label for="office">{{ __('filing.who.office') }}</label>
                <p class="hint" id="office-hint">{{ __('filing.who.office_hint') }}</p>
                <select id="office" name="office" aria-describedby="office-hint" aria-invalid="{{ $errors->has('office') ? 'true' : 'false' }}">
                    <option value="">{{ __('filing.who.office_none') }}</option>
                    @foreach ($offices as $group)
                        <optgroup label="{{ $group['name'] ?? __('filing.questions.regional_offices') }}">
                            @foreach ($group['offices'] as $option)
                                <option value="{{ $option['id'] }}" lang="{{ $option['lang'] }}"{{ $officeChosen === $option['id'] ? ' selected' : '' }}>{{ $option['name'] }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                @error('office')
                    <p class="error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <fieldset class="field">
                <legend>{{ __('filing.where.date') }}</legend>
                <p class="hint" id="date-hint">{{ __('filing.where.date_hint') }}</p>
                <div class="date-row">
                    <div class="field">
                        <label for="day">{{ __('filing.where.day') }}</label>
                        <select id="day" name="day" aria-describedby="date-hint" aria-invalid="{{ $errors->has('day') ? 'true' : 'false' }}">
                            <option value="">–</option>
                            @foreach (range(1, 30) as $option)
                                <option value="{{ $option }}"{{ (int) old('day', $day) === $option ? ' selected' : '' }}>{{ $option }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="month">{{ __('filing.where.month') }}</label>
                        <select id="month" name="month" aria-invalid="{{ $errors->has('day') ? 'true' : 'false' }}">
                            <option value="">–</option>
                            @foreach (range(1, 13) as $option)
                                <option value="{{ $option }}"{{ (int) old('month', $month) === $option ? ' selected' : '' }}>{{ __('common.month.ec.'.$option) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="year">{{ __('filing.where.year') }}</label>
                        <select id="year" name="year" aria-invalid="{{ $errors->has('day') ? 'true' : 'false' }}">
                            <option value="">–</option>
                            @foreach ($years as $option)
                                <option value="{{ $option }}"{{ (int) old('year', $year) === $option ? ' selected' : '' }}>{{ $option }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                @error('day')
                    <p class="error" role="alert">{{ $message }}</p>
                @enderror
            </fieldset>
            <button class="button" type="submit">{{ __('filing.next') }}</button>
        </form>
        <p><a href="{{ route('citizen.filing.kind') }}">{{ __('filing.back') }}</a></p>
    </div>
</x-citizen.layout>
