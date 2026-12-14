@props(['texts'])
{{-- Q266: the words a form held when the citizen's time on the site ended, to copy; nothing here was sent or kept. --}}
@if ($texts !== [])
    <section class="kept" data-kept="words" aria-labelledby="kept-title">
        <h2 id="kept-title">{{ __('site.error.kept.title') }}</h2>
        <p>{{ __('site.error.kept.text') }}</p>
        @foreach ($texts as $text)
            <div class="field">
                <label for="kept-{{ $loop->iteration }}">{{ __('site.error.kept.label', ['number' => $loop->iteration]) }}</label>
                <textarea id="kept-{{ $loop->iteration }}" rows="6" readonly>{{ $text }}</textarea>
            </div>
        @endforeach
    </section>
@endif
