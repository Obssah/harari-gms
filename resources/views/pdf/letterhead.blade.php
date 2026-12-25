{{--
    The letterhead of every printed document (design refresh, part 3; issue #1148): the regional
    emblem (ADR-0045), the region in small capitals over the system's name, and a teal rule over
    a gold one. The emblem is this site's own file (public/img/emblem.svg: paths only), set
    inline, so the PDF renderer reads nothing from outside its own files. dompdf draws it as the
    browsers do (checked on 2026-12-25 with tools/emblem/check_pdf.php). The official vector
    replaces the file when the client supplies it (Q02). Tables only, no flex or grid.
    Takes $region, $system and, optionally, $aside (lines set to the right, such as a reference).
--}}
@php
    $emblemSvg = (string) file_get_contents(public_path('img/emblem.svg'));
@endphp
<table class="lh">
    <tr>
        <td class="lh-mark"><img src="data:image/svg+xml;base64,{{ base64_encode($emblemSvg) }}" alt=""></td>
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
