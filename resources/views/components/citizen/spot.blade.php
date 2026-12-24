@props(['name'])
{{-- Small pictures for cards (ADR-0044; issue #1100): writing a grievance, the receipt kept safe, the case followed to its end, and the rights shield. Drawn for this site; decorative only. --}}
<svg {{ $attributes->merge(['class' => 'spot']) }} viewBox="0 0 120 96" width="120" height="96" aria-hidden="true" focusable="false">
    @switch($name)
        @case('write')
            <rect x="34" y="12" width="56" height="74" rx="8" fill="rgba(0,0,0,.12)"/>
            <rect x="30" y="8" width="56" height="74" rx="8" fill="#FFFFFF"/>
            <rect x="40" y="22" width="36" height="6" rx="3" fill="#0B5E63"/>
            <rect x="40" y="36" width="28" height="6" rx="3" fill="#0B5E63"/>
            <rect x="40" y="50" width="34" height="6" rx="3" fill="#0B5E63"/>
            <g transform="rotate(38 86 56)"><rect x="80" y="28" width="12" height="46" rx="3" fill="#F2B93B"/><path d="M80 74h12l-6 12z" fill="#1B2629"/></g>
            @break
        @case('receipt')
            <path d="M60 8l32 12v26c0 20-14 34-32 40-18-6-32-20-32-40V20z" fill="#0B5E63"/>
            <path d="M60 8v78c18-6 32-20 32-40V20z" fill="rgba(0,0,0,.14)"/>
            <path d="M46 46l10 10 20-22" fill="none" stroke="#FFFFFF" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"/>
            @break
        @case('follow')
            <path d="M18 70c18-30 34 10 52-18s24-22 34-24" fill="none" stroke="#D9623B" stroke-width="5" stroke-linecap="round" stroke-dasharray="2 11"/>
            <circle cx="18" cy="70" r="9" fill="#D9623B"/>
            <circle cx="62" cy="56" r="9" fill="#D9623B"/>
            <circle cx="96" cy="30" r="15" fill="#FFFFFF" stroke="#0B5E63" stroke-width="5"/>
            <path d="M107 41l9 9" stroke="#0B5E63" stroke-width="6" stroke-linecap="round"/>
            <path d="M90 30l4 4 8-8" fill="none" stroke="#246B30" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"/>
            @break
        @case('rights')
            <path d="M60 8l32 12v26c0 20-14 34-32 40-18-6-32-20-32-40V20z" fill="#073F43"/>
            <path d="M60 8v78c18-6 32-20 32-40V20z" fill="rgba(0,0,0,.14)"/>
            <path d="M46 46l10 10 20-22" fill="none" stroke="#F2B93B" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"/>
            @break
    @endswitch
</svg>
