{{--
    The console's top bar, as the Gate D prototype draws it (App\Filament\Support\ConsoleTopbar; issue #1175).
    The search field has no name: the words reach the Search page only through sessionStorage, never in an address.
--}}
<div class="console-topbar">
    @if ($search !== null)
        <form class="console-topbar-search" role="search" action="{{ $search }}" method="get"
            x-data="{ q: '' }"
            x-on:submit.prevent="if (q.trim() !== '') { sessionStorage.setItem(@js($key), q.trim()) } window.location.assign(@js($search))">
            <label for="console-topbar-q" class="sr-only">{{ __('Search cases') }}</label>
            <x-filament::icon icon="heroicon-m-magnifying-glass" class="console-topbar-search-icon" />
            <input id="console-topbar-q" type="search" x-model="q" maxlength="{{ $max }}" autocomplete="off" spellcheck="false"
                placeholder="{{ __('Search case number or words…') }}">
        </form>
    @endif

    <span class="console-topbar-chip console-topbar-date">
        <x-filament::icon icon="heroicon-m-calendar-days" class="console-topbar-chip-icon" />
        {{ $today }}
    </span>

    @if ($mfa)
        <span class="console-topbar-chip console-topbar-mfa" title="{{ __('Every sign-in asks for a code from your authenticator app.') }}">
            <x-filament::icon icon="heroicon-m-shield-check" class="console-topbar-chip-icon" />
            {{ __('2FA on') }}
        </span>
    @endif

    <a href="{{ $notifications }}" class="console-topbar-bell"
        aria-label="{{ $unread > 0 ? __('Notifications, :count unread', ['count' => $unread]) : __('Notifications, none unread') }}">
        <x-filament::icon icon="heroicon-o-bell" class="console-topbar-bell-icon" />
        @if ($badge !== null)
            <span class="console-topbar-bell-count" aria-hidden="true">{{ $badge }}</span>
        @endif
    </a>

    <span class="console-topbar-who" @if ($roles !== []) title="{{ implode('; ', $roles) }}" @endif>
        <b>{{ $name }}</b>@if ($role !== null)<span class="console-topbar-role"> · {{ $role }}@if ($more > 0) {{ __('and :count more', ['count' => $more]) }}@endif</span>@endif
    </span>
</div>
