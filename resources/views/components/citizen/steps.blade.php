@props(['current'])
{{-- Where the filer is in the filing steps (A04-A13): numbered dots with the step's name, the steps before marked done, the current one marked for screen readers (design refresh, issue #988). --}}
@php($all = ['how', 'what', 'kind', 'where', 'review'])
@php($at = array_search($current, $all, true))
<ol class="steps" aria-label="{{ __('filing.steps') }}">
    @foreach ($all as $number => $step)
        <li data-step="{{ $step }}" aria-current="{{ $step === $current ? 'step' : 'false' }}"@if ($at !== false && $number < $at) class="done"@endif><span class="step-dot" aria-hidden="true">@if ($at !== false && $number < $at)<x-citizen.icon name="check" />@else{{ $number + 1 }}@endif</span> <span class="step-name"><span class="visually-hidden">{{ __('filing.step', ['n' => $number + 1, 'name' => '']) }}</span>{{ __('filing.step.'.$step) }}</span></li>
    @endforeach
</ol>
