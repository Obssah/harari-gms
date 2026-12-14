{{--
    The player for a sound's safe copy (ADR-0038; issues #972 and #973):
    the page dispatches gms-listen with the cleaned Opus copy, once per
    opening, and the browser keeps it only as a blob while the page is open.
--}}
<div class="mb-3 space-y-1 text-sm" x-data="{ src: null }" x-show="src" x-cloak data-evidence="player"
    x-on:gms-listen.window="if (src) { URL.revokeObjectURL(src) } src = URL.createObjectURL(new Blob([Uint8Array.from(atob($event.detail.sound), (c) => c.charCodeAt(0))], { type: $event.detail.type })); $nextTick(() => $refs.player.play().catch(() => {}))">
    <p class="font-medium">{{ __('The safe copy of the sound, without metadata') }}</p>
    <audio controls class="w-full" x-ref="player" x-bind:src="src"></audio>
</div>
