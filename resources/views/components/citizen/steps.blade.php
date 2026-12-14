@props(['current'])
{{-- Where the filer is in the filing steps (A04-A13): plain text, the current step marked for screen readers. --}}
<ol class="steps" aria-label="{{ __('filing.steps') }}">
    @foreach (['how', 'what', 'kind', 'where', 'review'] as $number => $step)
        <li data-step="{{ $step }}" aria-current="{{ $step === $current ? 'step' : 'false' }}">{{ __('filing.step', ['n' => $number + 1, 'name' => __('filing.step.'.$step)]) }}</li>
    @endforeach
</ol>
