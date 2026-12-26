{{--
    What a step-up code is for (screen C01b; App\Filament\Support\StepUpCode::summary; issue #1197):
    the open dialog's action and, on the case page, the case number. Above the code field.
--}}
<dl class="console-step-up">
    @if ($action !== null)
        <div class="console-step-up-row">
            <dt>{{ __('Action') }}</dt>
            <dd>{{ $action }}</dd>
        </div>
    @endif
    @if ($case !== null)
        <div class="console-step-up-row">
            <dt>{{ __('Case') }}</dt>
            <dd class="console-step-up-case">{{ $case }}</dd>
        </div>
    @endif
</dl>
