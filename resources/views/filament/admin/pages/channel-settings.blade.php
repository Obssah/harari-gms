<x-filament-panels::page>
    <p class="text-sm">
        {{ __('Pause a channel at once if its gateway misbehaves; notices wait and nothing is lost. Telegram is off and there is no USSD.') }}
    </p>

    {{-- The prototype's D16 cards (issue #1227). --}}
    <ul class="console-score-cards">
        @foreach ($this->channelCards() as $card)
            <li class="console-score-card">
                <div class="console-admin-card-head">
                    <h3 class="console-score-name">{{ $card['name'] }}</h3>
                    <x-filament::badge :color="$card['color']">{{ $card['status'] }}</x-filament::badge>
                </div>
                <dl class="console-admin-facts">
                    @foreach ($card['facts'] as $label => $value)
                        <dt>{{ $label }}</dt>
                        <dd>{{ $value }}</dd>
                    @endforeach
                </dl>
            </li>
        @endforeach
    </ul>
    <p class="text-sm console-admin-tile-note">{{ __('USSD is out of scope: it is not offered.') }}</p>

    {{ $this->table }}
</x-filament-panels::page>
