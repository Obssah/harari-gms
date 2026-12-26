<x-filament-panels::page>
    <p class="text-sm">
        {{ __('How long each retention class keeps a closed case before it becomes a tombstone: the case keeps its reference, category, office, closing date and closure reason, and nothing else. Cases under a legal hold wait. ⚠ These periods are working values until they are legally confirmed.') }}
    </p>

    @php($holds = $this->holds())
    <p class="text-sm console-admin-summary">
        {{ trans_choice(':count legal hold is in force: the cases it covers wait.|:count legal holds are in force: the cases they cover wait.', $holds['in_force']) }}
        <x-filament::link :href="$holds['url']" icon="heroicon-m-arrow-right" icon-position="after">{{ __('Open Legal holds') }}</x-filament::link>
    </p>

    {{ $this->table }}
</x-filament-panels::page>
