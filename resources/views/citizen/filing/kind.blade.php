{{-- Screen A07: what kind of grievance, optional (issue #866; Q248). Only a category with nothing under it can be picked. --}}
<x-citizen.layout :title="__('filing.kind.title')" :band="true">
    <div class="wrap narrow">
        <x-citizen.steps current="kind" />
        <h1>{{ __('filing.kind.title') }}</h1>
        <p>{{ __('filing.kind.lead') }}</p>
        @php
            $chosen = (string) old('category', $draft['category_id'] ?? '');
        @endphp
        <form class="form" method="post" action="{{ route('citizen.filing.kind.save') }}">
            @csrf
            <fieldset class="field">
                <legend>{{ __('filing.kind.category') }}</legend>
                <div class="options options-column kinds">
                    <label class="option option-wide" data-kind="none">
                        <input type="radio" name="category" value="" @checked($chosen === '')> {{ __('filing.kind.none') }}
                    </label>
                    @foreach ($categories as $category)
                        @if ($category['leaf'])
                            <label class="option option-wide" data-kind="leaf" data-depth="{{ $category['depth'] }}">
                                <input type="radio" name="category" value="{{ $category['id'] }}" @checked($chosen === $category['id'])> <span lang="{{ $category['lang'] }}">{{ $category['name'] }}</span>
                            </label>
                        @else
                            <p class="kind-group" data-kind="group" data-depth="{{ $category['depth'] }}" lang="{{ $category['lang'] }}">{{ $category['name'] }}</p>
                        @endif
                    @endforeach
                </div>
                @error('category')
                    <p class="error" role="alert">{{ $message }}</p>
                @enderror
            </fieldset>
            <button class="button" type="submit">{{ __('filing.next') }}</button>
        </form>
        <p><a href="{{ route('citizen.filing.what') }}">{{ __('filing.back') }}</a></p>
    </div>
</x-citizen.layout>
