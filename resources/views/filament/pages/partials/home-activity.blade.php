{{-- "Recent activity" on the staff home (issue #1155): the newest notices and alerts, from the notification centre. --}}
<x-filament::section :heading="__('Recent activity')" :description="$activity['unread'] > 0 ? __(':count unread', ['count' => $activity['unread']]) : __('All read.')">
    @if ($activity['items'] === [])
        <p class="console-home-empty">{{ __('Nothing new yet. Notices about your cases will appear here.') }}</p>
    @else
        <ol class="console-home-timeline">
            @foreach ($activity['items'] as $item)
                <li @class(['console-home-unread' => $item['unread']])>
                    <span class="console-home-when">{{ $item['at'] }}</span>
                    <span>
                        {{ $item['label'] }}
                        @if ($item['reference'] !== null)
                            @if ($item['url'] !== null)
                                <a class="console-home-ref" href="{{ $item['url'] }}">{{ $item['reference'] }}</a>
                            @else
                                <span class="console-home-ref">{{ $item['reference'] }}</span>
                            @endif
                        @endif
                    </span>
                </li>
            @endforeach
        </ol>
    @endif
    <p class="console-home-actions"><a class="console-home-link" href="{{ $activity['url'] }}">{{ __('All notifications') }}</a></p>
</x-filament::section>
