{{-- The two cases side by side in the merge dialog (screen C08; issue #1189): this case, which closes as merged, and the case it goes into. --}}
<div class="console-case-merge">
    @foreach ([['card' => $merge['this'], 'role' => __('This case: closes as merged'), 'primary' => false], ['card' => $merge['other'], 'role' => __('Stays open: the citizen follows it'), 'primary' => true]] as $side)
        <section @class(['console-case-merge-card', 'console-case-merge-primary' => $side['primary']]) aria-label="{{ $side['role'] }}">
            <p class="console-case-merge-role">{{ $side['role'] }}</p>
            @if ($side['card'] !== null)
                <p class="console-case-merge-ref">{{ $side['card']['reference'] }}</p>
                <p class="console-case-merge-title">{{ $side['card']['title'] }}</p>
                <p class="console-case-merge-meta">{{ $side['card']['office'] ?? __('No lead office yet') }}@if ($side['card']['place'] !== null) · {{ $side['card']['place'] }}@endif</p>
                <p class="console-case-merge-meta">{{ $side['card']['state'] }} · {{ $side['card']['filed'] }}</p>
            @elseif ($merge['typed'])
                <p class="console-case-merge-empty">{{ __('No other case with that number that you can see.') }}</p>
            @else
                <p class="console-case-merge-empty">{{ __('Type the number of the case to merge into, and it shows here.') }}</p>
            @endif
        </section>
    @endforeach
</div>
