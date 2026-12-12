<div class="space-y-6">
    @foreach ($versions as $version)
        <section class="space-y-2">
            <h3 class="text-sm font-semibold">
                {{ __('Version :n', ['n' => $version['version']]) }} · {{ $version['published_by_name'] ?? __('Seeded default') }} · {{ $version['published_at'] }}
            </h3>
            @if ($version['reason'] !== null)
                <p class="text-sm">{{ $version['reason'] }}</p>
            @endif
            <dl class="grid grid-cols-1 gap-x-4 gap-y-1 text-sm sm:grid-cols-2">
                @foreach ($labels as $key => $label)
                    <div class="flex justify-between gap-2">
                        <dt>{{ $label }}</dt>
                        <dd class="font-mono">{{ $version['numbers'][$key] }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>
    @endforeach
</div>
