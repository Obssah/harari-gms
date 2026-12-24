@props(['name'])
{{-- Small pictures for cards and page headers (ADR-0044; issues #1100, #1104): writing a grievance, the receipt kept safe, the case followed to its end, the rights shield, a signpost, a phone call, a walk-in desk, a chart, a conversation, a data sheet and an account card. Drawn for this site; decorative only. --}}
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
        @case('where')
            <ellipse cx="60" cy="88" rx="28" ry="5" fill="rgba(0,0,0,.12)"/>
            <rect x="56" y="10" width="8" height="78" rx="4" fill="#1B2629"/>
            <path d="M64 18h34l10 11-10 11H64z" fill="#0B5E63"/>
            <path d="M56 46H24L14 57l10 11h32z" fill="#D9623B"/>
            <rect x="70" y="26" width="22" height="5" rx="2.5" fill="#FFFFFF"/>
            <rect x="26" y="54" width="22" height="5" rx="2.5" fill="#FFFFFF"/>
            @break
        @case('call')
            <rect x="38" y="14" width="44" height="74" rx="10" fill="rgba(0,0,0,.12)"/>
            <rect x="34" y="10" width="44" height="74" rx="10" fill="#A61B28"/>
            <rect x="40" y="20" width="32" height="50" rx="4" fill="#FFFFFF"/>
            <circle cx="56" cy="77" r="3.5" fill="#FFFFFF"/>
            <rect x="46" y="30" width="20" height="5" rx="2.5" fill="#A61B28"/>
            <rect x="46" y="41" width="14" height="5" rx="2.5" fill="#F2B93B"/>
            <rect x="46" y="52" width="18" height="5" rx="2.5" fill="#A61B28"/>
            <path d="M88 34a16 16 0 0 1 0 26" fill="none" stroke="#F2B93B" stroke-width="5" stroke-linecap="round"/>
            <path d="M98 26a28 28 0 0 1 0 42" fill="none" stroke="#F2B93B" stroke-width="5" stroke-linecap="round"/>
            @break
        @case('desk')
            <circle cx="60" cy="24" r="11" fill="#8D5A3C"/>
            <path d="M49 22a11 11 0 0 1 22 0c-5-5-17-6-22 0z" fill="#04292C"/>
            <rect x="42" y="36" width="36" height="30" rx="14" fill="#0B5E63"/>
            <rect x="10" y="52" width="100" height="9" rx="4.5" fill="#F2B93B"/>
            <rect x="16" y="60" width="88" height="28" rx="4" fill="#E9CFA0"/>
            <rect x="16" y="60" width="88" height="6" fill="rgba(0,0,0,.08)"/>
            <g transform="rotate(-8 84 46)"><rect x="74" y="38" width="22" height="16" rx="2" fill="#FFFFFF"/><rect x="78" y="43" width="14" height="3" rx="1.5" fill="#0B5E63"/></g>
            @break
        @case('chart')
            <rect x="22" y="46" width="18" height="38" rx="4" fill="#0B5E63"/>
            <rect x="51" y="24" width="18" height="60" rx="4" fill="#F2B93B"/>
            <rect x="80" y="36" width="18" height="48" rx="4" fill="#D9623B"/>
            <rect x="14" y="84" width="92" height="5" rx="2.5" fill="#073F43"/>
            <path d="M20 36l22-14 20 8 30-20" fill="none" stroke="#073F43" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>
            <circle cx="92" cy="10" r="5" fill="#073F43"/>
            @break
        @case('talk')
            <path d="M10 22a12 12 0 0 1 12-12h46a12 12 0 0 1 12 12v20a12 12 0 0 1-12 12H36l-12 11V54h-2a12 12 0 0 1-12-12z" fill="#0B5E63"/>
            <rect x="22" y="24" width="44" height="5" rx="2.5" fill="#FFFFFF"/>
            <rect x="22" y="36" width="30" height="5" rx="2.5" fill="#9BE0D6"/>
            <path d="M42 50a12 12 0 0 1 12-12h44a12 12 0 0 1 12 12v18a12 12 0 0 1-12 12h-2v11L84 80H54a12 12 0 0 1-12-12z" fill="#F2B93B"/>
            <path d="M62 60l7 7 14-15" fill="none" stroke="#073F43" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/>
            @break
        @case('data')
            <rect x="24" y="12" width="62" height="76" rx="8" fill="rgba(0,0,0,.12)"/>
            <rect x="20" y="8" width="62" height="76" rx="8" fill="#FFFFFF"/>
            <rect x="20" y="8" width="62" height="16" rx="8" fill="#0B5E63"/>
            <rect x="20" y="16" width="62" height="8" fill="#0B5E63"/>
            <path d="M20 40h62M20 54h62M20 68h62M41 24v60M62 24v60" stroke="#C9DAD8" stroke-width="2"/>
            <circle cx="88" cy="70" r="18" fill="#F2B93B"/>
            <path d="M88 60v18M80 71l8 8 8-8" fill="none" stroke="#073F43" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round"/>
            @break
        @case('account')
            <rect x="20" y="20" width="86" height="60" rx="10" fill="rgba(0,0,0,.12)"/>
            <rect x="16" y="16" width="86" height="60" rx="10" fill="#FFFFFF"/>
            <rect x="16" y="16" width="86" height="12" rx="6" fill="#0B5E63"/>
            <rect x="16" y="22" width="86" height="6" fill="#0B5E63"/>
            <circle cx="40" cy="46" r="9" fill="#D9623B"/>
            <path d="M27 68a13 13 0 0 1 26 0z" fill="#D9623B"/>
            <rect x="60" y="40" width="32" height="5" rx="2.5" fill="#073F43"/>
            <rect x="60" y="51" width="24" height="5" rx="2.5" fill="#C9DAD8"/>
            <rect x="60" y="62" width="28" height="5" rx="2.5" fill="#F2B93B"/>
            @break
    @endswitch
</svg>
