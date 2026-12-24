@props(['current'])
{{-- Where the filer is in the filing steps (A04-A14; ADR-0042): "Step 2 of 6" in words, over a thin bar of six parts. The list names each step for a screen reader and marks the current one. --}}
@php
    $all = ['what' => 'what', 'kind' => 'kind', 'where' => 'where', 'how' => 'who', 'review' => 'check', 'send' => 'send'];
    $at = array_search($current, array_keys($all), true);
@endphp
<ol class="steps" aria-label="{{ __('filing.steps') }}">
    @foreach (array_keys($all) as $number => $step)
        <li data-step="{{ $step }}" aria-current="{{ $step === $current ? 'step' : 'false' }}"@if ($at !== false && $number < $at) class="done"@endif><span class="visually-hidden">{{ __('filing.step', ['n' => $number + 1, 'name' => __('filing.step.'.$all[$step])]) }}</span></li>
    @endforeach
</ol>
@if ($at !== false)
    <p class="step-now" aria-hidden="true">{{ __('filing.step_of', ['n' => $at + 1, 'total' => count($all)]) }}</p>
@endif
