<div class="text-sm">
    @if ($filer === null)
        <p>{{ __('You are no longer the officer on this case, so you do not see who filed it.') }}</p>
    @else
        <dl class="grid grid-cols-1 gap-2 sm:grid-cols-2">
            <div><dt class="font-medium">{{ __('Name') }}</dt><dd>{{ $filer->name ?? __('No name given') }}</dd></div>
            <div><dt class="font-medium">{{ __('Phone') }}</dt><dd class="font-mono">{{ $filer->phone }}</dd></div>
        </dl>
    @endif
</div>
