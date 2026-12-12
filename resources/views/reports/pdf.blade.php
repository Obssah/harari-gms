<!DOCTYPE html>
{{-- A scheduled report's PDF (C19; Q117, Q118; issue #315). Colours from design-tokens.json (teal-700, ink, ink-2). Drawn by dompdf from ReportLayout; every fixed text comes through __() in the report's language. --}}
<html lang="{{ $layout['locale'] }}">
<head>
    <meta charset="utf-8">
    <title>{{ $layout['title'] }}</title>
    <style>
        @font-face { font-family: 'Noto Sans'; font-weight: normal; src: url('{{ $fonts }}/NotoSans-Regular.ttf') format('truetype'); }
        @font-face { font-family: 'Noto Sans'; font-weight: bold; src: url('{{ $fonts }}/NotoSans-Bold.ttf') format('truetype'); }
        @font-face { font-family: 'Noto Sans Ethiopic'; font-weight: normal; src: url('{{ $fonts }}/NotoSansEthiopic-Regular.ttf') format('truetype'); }
        @font-face { font-family: 'Noto Sans Ethiopic'; font-weight: bold; src: url('{{ $fonts }}/NotoSansEthiopic-Bold.ttf') format('truetype'); }
        @page { size: a4 landscape; margin: 14mm 12mm 16mm 12mm; }
        body { font-family: 'Noto Sans', 'Noto Sans Ethiopic'; font-size: 9pt; line-height: 1.4; color: #1B2629; }
        .head { border-bottom: 2pt solid #0B5E63; padding-bottom: 5pt; margin-bottom: 10pt; }
        .title { font-weight: bold; font-size: 13pt; color: #0B5E63; }
        .system { font-size: 9pt; color: #4D5E63; }
        .meta { margin-bottom: 10pt; }
        table.figures { width: 100%; border-collapse: collapse; }
        .figures th { font-size: 8pt; text-align: right; vertical-align: bottom; border-bottom: 1pt solid #0B5E63; padding: 3pt 4pt; }
        .figures th.office, .figures td.office { text-align: left; }
        .figures td { text-align: right; border-bottom: 0.5pt solid #c9d6d8; padding: 3pt 4pt; }
        .notes { margin-top: 10pt; font-size: 8pt; color: #4D5E63; }
        .notes p { margin: 0 0 3pt 0; }
    </style>
</head>
<body>
    <div class="head">
        <div class="title">{{ $layout['title'] }}</div>
        <div class="system">{{ __('brand.system', [], $layout['locale']) }}</div>
    </div>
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
        @foreach ($layout['rows'] as $row)
            <tr>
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
