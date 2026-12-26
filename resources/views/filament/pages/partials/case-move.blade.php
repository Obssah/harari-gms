{{-- The transfer and escalate dialog as one (screen C07; issue #1186): the switch between the two above the form; what happens next and the ladder below it. --}}
@if ($part === 'switch')
    @if (count($move['choices']) > 1)
        <div class="console-case-move-switch" role="group" aria-label="{{ __('Transfer or escalate') }}">
            @foreach ($move['choices'] as $choice)
                @if ($choice['current'])
                    <button type="button" class="console-case-move-choice" aria-pressed="true">{{ $choice['label'] }}</button>
                @else
                    <button type="button" class="console-case-move-choice" aria-pressed="false" wire:click="replaceMountedAction('{{ $choice['name'] }}')">{{ $choice['label'] }}</button>
                @endif
            @endforeach
        </div>
    @endif
@else
    <div class="console-case-move">
        <p class="console-case-move-note">{{ $move['note'] }}</p>
        <h4 class="console-case-move-title">{{ __('Escalation ladder') }}</h4>
        <ol class="console-case-ladder">
            @foreach ($move['ladder'] as $step)
                <li @class(['console-case-ladder-step', 'console-case-ladder-now' => $step['now']]) aria-current="{{ $step['now'] ? 'step' : 'false' }}"><span class="console-case-ladder-name"><span class="console-case-ladder-level">{{ $step['level'] }}</span> {{ $step['label'] }}@if ($step['now'])<span class="console-case-ladder-mark">{{ __('now') }}</span>@endif</span></li>
            @endforeach
        </ol>
    </div>
@endif
