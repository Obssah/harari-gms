{{--
    Everything in this console (issue #1159): every page of the menu, in
    the Gate D order. A page the person may open is a link; the others
    show who opens them, so nothing the console offers is hidden.
--}}
<section class="console-home-map" aria-labelledby="console-home-map-title">
    <h2 id="console-home-map-title" class="console-home-map-title">{{ __('Everything in this console') }}</h2>
    <p class="console-home-map-lead">{{ __('Pages you can open are links. The others name the roles that open them; an administrator asks for a role and a second administrator approves it.') }}</p>
    <div class="console-home-map-groups">
        @foreach ($map as $group)
            <div class="console-home-map-group">
                <h3 class="console-home-map-group-title">
                    {{ $group['group'] }}
                    <span class="console-home-map-count">{{ __(':open of :all open to you', ['open' => $group['open'], 'all' => count($group['pages'])]) }}</span>
                </h3>
                <ul>
                    @foreach ($group['pages'] as $page)
                        @if ($page['url'] !== null)
                            <li class="console-home-map-page is-open"><a class="console-home-link" href="{{ $page['url'] }}">{{ $page['label'] }}</a></li>
                        @else
                            <li class="console-home-map-page is-closed">
                                <span class="console-home-map-label">{{ $page['label'] }}</span>
                                <span class="console-home-map-roles">{{ __('for :roles', ['roles' => $page['roles']]) }}</span>
                            </li>
                        @endif
                    @endforeach
                </ul>
            </div>
        @endforeach
    </div>
    @isset($note)
        <p class="console-home-map-note">{{ $note }}</p>
    @endisset
</section>
