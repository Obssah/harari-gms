@php($chain = $this->chain())
<x-filament-panels::page>
    @if ($chain !== null)
        {{-- The last check of the chain, as the prototype's C20 shows it by the title (issue #1220). --}}
        <div class="console-audit-chain">
            @if ($chain['state'] === 'sound')
                <x-filament::badge color="success" icon="heroicon-o-shield-check">{{ __('Chain verified · :count entries', ['count' => number_format($chain['entries'])]) }}</x-filament::badge>
            @elseif ($chain['state'] === 'problem')
                <x-filament::badge color="danger" icon="heroicon-o-shield-exclamation">{{ __('Chain problem found') }}</x-filament::badge>
            @else
                <x-filament::badge color="gray" icon="heroicon-o-shield-exclamation">{{ __('Chain not checked yet · :count entries', ['count' => number_format($chain['entries'])]) }}</x-filament::badge>
            @endif
            <span class="console-audit-chain-note">
                @if ($chain['checked_at'] !== null)
                    {{ __('Checked :at.', ['at' => $chain['checked_at']]) }}
                @endif
                @if ($chain['newer'] > 0)
                    {{ trans_choice(':count newer event is not checked yet.|:count newer events are not checked yet.', $chain['newer'], ['count' => number_format($chain['newer'])]) }}
                @endif
                <a class="underline" href="{{ \App\Filament\Admin\Pages\AuditIntegrity::getUrl() }}">{{ __('Audit integrity') }}</a>
            </span>
        </div>
    @endif

    <p class="text-sm">
        {{ __('Every event on the audit log that you may read, newest first, 50 at a time. Filter by who acted, the case, the action or its start (such as "case"), and the days. A case\'s events show only while you may see the case. Times are in Addis Ababa.') }}
    </p>

    {{ $this->table }}
</x-filament-panels::page>
