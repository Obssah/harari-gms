<!DOCTYPE html>
{{-- A scheduled report's PDF (C19; Q117, Q118; issue #315). The shared letterhead and print styles (pdf/letterhead, pdf/styles; design refresh, part 3). Drawn by dompdf from ReportLayout; every fixed text comes through __() in the report's language. --}}
<html lang="{{ $layout['locale'] }}">
<head>
    <meta charset="utf-8">
    <title>{{ $layout['title'] }}</title>
    <style>
        @include('pdf.styles')
        @page { size: a4 landscape; margin: 12mm 12mm 16mm 12mm; }
        body { font-size: 9pt; line-height: 1.4; }
        .meta { margin: -2pt 0 10pt 0; color: #4D5E63; }
        table.figures { width: 100%; border-collapse: collapse; }
        .figures th { font-size: 7pt; font-weight: bold; letter-spacing: .5pt; text-transform: uppercase; color: #4D5E63; text-align: right; vertical-align: bottom; background-color: #F6F3EA; border-bottom: 1.2pt solid #0B5E63; padding: 5pt 5pt; }
        .figures th.office, .figures td.office { text-align: left; }
        .figures td { text-align: right; border-bottom: 0.5pt solid #E0DCCF; padding: 4pt 5pt; }
        .figures td.office { font-weight: bold; color: #073F43; }
        .figures tr.even td { background-color: #FFFDF6; }
        .notes { margin-top: 10pt; padding-top: 5pt; border-top: 0.6pt solid #F2B93B; font-size: 7.5pt; color: #4D5E63; }
        .notes p { margin: 0 0 3pt 0; }
    </style>
</head>
<body>
    @include('pdf.letterhead', ['region' => __('brand.region', [], $layout['locale']), 'system' => __('brand.system', [], $layout['locale'])])
    <h1 class="doc-title">{{ $layout['title'] }}</h1>
    <div class="meta">
        <div>{{ $layout['scope'] }}</div>
        <div>{{ $layout['period'] }}</div>
        @if ($layout['facts'] !== null)
            <div>{{ $layout['facts'] }}</div>
        @endif
    </div>
    <table class="figures">
        <tr>
            @foreach ($layout['columns'] as $i => $column)
                <th @class(['office' => $i === 0])>{{ $column }}</th>
            @endforeach
        </tr>
        @foreach ($layout['rows'] as $r => $row)
            <tr @class(['even' => $r % 2 === 1])>
                <td class="office">{{ $row['office'] }}</td>
                @foreach ($row['cells'] as $cell)
                    <td>{{ $cell }}</td>
                @endforeach
            </tr>
        @endforeach
    </table>
    <div class="notes">
        @foreach ($layout['notes'] as $note)
            <p>{{ $note }}</p>
        @endforeach
    </div>
</body>
</html>
