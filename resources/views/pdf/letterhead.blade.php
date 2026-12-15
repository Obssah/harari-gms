{{--
    The letterhead of every printed document (design refresh, part 3): the site's own mark,
    the region in small capitals over the system's name, and a teal rule over a gold one.
    It is not the regional emblem, which waits for permission (Q02). White paper, so a kebele
    office's printer spends little toner. Drawn by dompdf: tables only, no flex or grid.
    Takes $region, $system and, optionally, $aside (lines set to the right, such as a reference).
--}}
@php
    $markSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40" width="40" height="40">'
        .'<rect width="40" height="40" rx="11" fill="#F2B93B"/>'
        .'<path d="M11 31V19a9 9 0 0 1 18 0v12" fill="none" stroke="#073F43" stroke-width="3.2" stroke-linecap="round"/>'
        .'<path d="M16.5 31v-8.5a3.5 3.5 0 0 1 7 0V31" fill="#073F43"/>'
        .'<circle cx="20" cy="9.5" r="1.6" fill="#073F43"/></svg>';
@endphp
<table class="lh">
    <tr>
        <td class="lh-mark"><img src="data:image/svg+xml;base64,{{ base64_encode($markSvg) }}" alt=""></td>
        <td class="lh-name">
            <div class="lh-region">{{ $region }}</div>
            <div class="lh-system">{{ $system }}</div>
        </td>
        @if (($aside ?? []) !== [])
            <td class="lh-aside">
                @foreach ($aside as $line)
                    <div>{{ $line }}</div>
                @endforeach
            </td>
        @endif
    </tr>
</table>
<div class="lh-rule"></div>
<div class="lh-rule-gold"></div>
