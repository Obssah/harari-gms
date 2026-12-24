@props(['name'])
{{-- Line icons for the citizen site (design refresh, issue #986): drawn here, so nothing is fetched from elsewhere; decorative only, the text next to each one carries the meaning. --}}
<svg {{ $attributes->merge(['class' => 'icon']) }} viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    @switch($name)
        @case('file')
            <path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h4"/>
            @break
        @case('track')
            <circle cx="11" cy="11" r="6.5"/><path d="m20 20-4.2-4.2"/><path d="M8.5 11.2l1.8 1.8 3.4-3.6"/>
            @break
        @case('rights')
            <path d="M12 3 4.5 6v5.5c0 4.6 3.1 8.3 7.5 9.5 4.4-1.2 7.5-4.9 7.5-9.5V6z"/><path d="m9 12 2.2 2.2L15.5 10"/>
            @break
        @case('arrow')
            <path d="M5 12h14M13 6l6 6-6 6"/>
            @break
        @case('check')
            <path d="m5 12.5 4.5 4.5L19 7.5"/>
            @break
        @case('eye-off')
            <path d="M3 3l18 18"/><path d="M10.6 5.1A10.7 10.7 0 0 1 12 5c6 0 9.5 7 9.5 7a17 17 0 0 1-3 3.9M6.4 6.4C3.9 8.1 2.5 12 2.5 12s3.5 7 9.5 7a9.6 9.6 0 0 0 4.4-1.1"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/>
            @break
        @case('pin')
            <path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0c0 5.4-6.5 11-6.5 11z"/><circle cx="12" cy="10" r="2.4"/>
            @break
        @case('mask')
            <circle cx="12" cy="8" r="3.6"/><path d="M4.5 20.5c.9-3.6 3.9-6 7.5-6s6.6 2.4 7.5 6"/><path d="M3 3l18 18"/>
            @break
        @case('phone')
            <path d="M5 4h3.5l1.6 4.2-2.2 1.4a11 11 0 0 0 6.5 6.5l1.4-2.2L20 15.5V19a1.5 1.5 0 0 1-1.6 1.5C10.7 20 4 13.3 3.5 5.6A1.5 1.5 0 0 1 5 4z"/>
            @break
        @case('building')
            <path d="M4 21h16M6 21V8l6-4 6 4v13"/><path d="M10 21v-4h4v4M9.5 11h.01M14.5 11h.01M9.5 14h.01M14.5 14h.01"/>
            @break
        @case('coin')
            <circle cx="12" cy="12" r="8.5"/><path d="M14.8 9.2c-.6-.9-1.6-1.4-2.8-1.4-1.6 0-2.8.9-2.8 2.1 0 2.8 5.8 1.4 5.8 4.2 0 1.2-1.3 2.1-3 2.1-1.3 0-2.4-.6-3-1.5M12 6v1.8M12 16.2V18"/>
            @break
        @case('alert')
            <path d="M12 3.5 2.8 19.5h18.4z"/><path d="M12 10v4M12 17h.01"/>
            @break
        @case('scale')
            <path d="M12 4v16M7 20h10M5 7h14"/><path d="m5 7-2.5 6a3 3 0 0 0 5 0zM19 7l-2.5 6a3 3 0 0 0 5 0z"/>
            @break
        @case('flag')
            <path d="M5 21V4M5 4h11l-2 4 2 4H5"/>
            @break
        @case('people')
            <circle cx="9" cy="8" r="3.2"/><path d="M3 20c.6-3.3 3-5.5 6-5.5s5.4 2.2 6 5.5"/><path d="M15.5 4.9a3.2 3.2 0 0 1 0 6.2M17.5 14.8c1.8.7 3 2.6 3.5 5.2"/>
            @break
        @case('help')
            <circle cx="12" cy="12" r="8.5"/><path d="M9.6 9.4a2.5 2.5 0 0 1 4.8.9c0 1.7-2.4 2.2-2.4 3.7M12 17h.01"/>
            @break
        @case('access')
            <circle cx="12" cy="12" r="8.5"/><circle cx="12" cy="7.6" r="1.1"/><path d="M8 10.2l4 .8 4-.8M12 11v3.2M12 14.2l-2 3.6M12 14.2l2 3.6"/>
            @break
        @case('laptop')
            <rect x="4" y="5" width="16" height="11" rx="1.5"/><path d="M2 19h20"/>
            @break
        @case('desk')
            <path d="M3 10h18M5 10v10M19 10v10M3 20h18"/><circle cx="12" cy="5.5" r="2.2"/>
            @break
        @case('print')
            <path d="M7 9V3h10v6"/><rect x="3.5" y="9" width="17" height="8" rx="1.5"/><path d="M7 14h10v7H7z"/>
            @break
        @case('lock')
            <rect x="5" y="10.5" width="14" height="10" rx="2"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3M12 14.5v2.5"/>
            @break
        @case('key')
            <circle cx="8" cy="15" r="4.5"/><path d="m11.2 11.8 8.3-8.3M16 7l2.5 2.5M14 9l2 2"/>
            @break
        @case('chart')
            <path d="M4 20h16"/><rect x="5.5" y="11" width="3.5" height="6.5" rx="1"/><rect x="10.25" y="6" width="3.5" height="11.5" rx="1"/><rect x="15" y="9" width="3.5" height="8.5" rx="1"/>
            @break
        @case('download')
            <path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>
            @break
        @case('chat')
            <path d="M4 5h16v11H9l-5 4z"/><path d="M8 9.5h8M8 12.5h5"/>
            @break
        @case('leave')
            <path d="M14 4h5v16h-5M10 8l-4 4 4 4M6 12h10"/>
            @break
        @case('home')
            <path d="M4 11 12 4l8 7"/><path d="M6 9.5V20h4.5v-5.5h3V20H18V9.5"/>
            @break
        @case('clock')
            <circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>
            @break
        @case('offline')
            <path d="M2.5 8.5a14 14 0 0 1 6-3.2M12 5c3.6 0 6.9 1.3 9.5 3.5M5.5 12a9.5 9.5 0 0 1 4.3-2.2M15.5 10.4a9.5 9.5 0 0 1 3 1.6M8.7 15.3a4.6 4.6 0 0 1 6.6 0"/><circle cx="12" cy="19" r="1" fill="currentColor"/><path d="m3 3 18 18"/>
            @break
        @case('again')
            <path d="M4.5 12a7.5 7.5 0 0 1 13-5.1L19.5 9"/><path d="M19.5 4.5V9H15"/><path d="M19.5 12a7.5 7.5 0 0 1-13 5.1L4.5 15"/><path d="M4.5 19.5V15H9"/>
            @break
        @case('person')
            <circle cx="12" cy="8" r="3.6"/><path d="M4.5 20.5c.9-3.6 3.9-6 7.5-6s6.6 2.4 7.5 6"/>
            @break
        @case('globe')
            <circle cx="12" cy="12" r="8.5"/><path d="M3.5 12h17M12 3.5c2.8 2.9 2.8 14.1 0 17M12 3.5c-2.8 2.9-2.8 14.1 0 17"/>
            @break
        @case('chevron-down')
            <path d="m6 9 6 6 6-6"/>
            @break
        @case('dove')
            <path d="M22 9l-2.5-1.2a3 3 0 0 0-5.3 1.4L14 11 8 3.5C6.3 7 6.8 10.3 9.4 12.8L2.5 15c1.8 3.2 5 5 8.7 4.7 4.3-.3 7.6-3.5 8-7.8L19.5 10z"/><path d="M9.4 12.8c1.3 1.1 2.9 1.7 4.6 1.7"/><path d="M5.5 20.5l2.3-1.3"/>
            @break
        @case('gate')
            <path d="M4 21V9l2.7 2 2.6-2L12 11l2.7-2 2.6 2L20 9v12"/><path d="M9 21v-4.5a3 3 0 0 1 6 0V21"/><path d="M2.5 21h19"/>
            @break
    @endswitch
</svg>
