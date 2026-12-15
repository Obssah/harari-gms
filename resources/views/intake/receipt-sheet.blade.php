<!DOCTYPE html>
{{-- The receipt sheet (screen A15; ADR-0017 control 6; threat model §6.1 control 6a; Q201; issue #723). The shared letterhead and print styles (pdf/letterhead, pdf/styles; design refresh, part 3). Drawn by dompdf from ReceiptSheet: the receipt, the notice tag when given, and fixed texts through __() in the sheet's language. Nothing about the case, and no PIN. --}}
<html lang="{{ $layout['locale'] }}">
<head>
    <meta charset="utf-8">
    <title>{{ $layout['texts']['title'] }}</title>
    <style>
        @include('pdf.styles')
        @page { size: a5 portrait; margin: 11mm 12mm 12mm 12mm; }
        body { font-size: 9.5pt; line-height: 1.3; }
        .lh-rule-gold { margin-bottom: 9pt; }
        .doc-title { font-size: 14pt; margin-bottom: 6pt; }
        .code { border: 1.4pt solid #0B5E63; border-radius: 8pt; padding: 6pt 8pt 7pt 8pt; margin-bottom: 7pt; text-align: center; }
        .code-tag { border-color: #F2B93B; background-color: #FDF1D2; }
        .label { font-size: 7.5pt; font-weight: bold; letter-spacing: 1pt; text-transform: uppercase; color: #4D5E63; margin-bottom: 3pt; }
        .receipt { font-family: 'Noto Sans'; font-weight: bold; font-size: 18pt; letter-spacing: 1.5pt; color: #073F43; }
        .tag { font-family: 'Noto Sans'; font-weight: bold; font-size: 14pt; letter-spacing: 1.5pt; color: #073F43; }
        .note { font-size: 8.5pt; color: #4D5E63; margin: 3pt 0 0 0; }
        .keep { border-left: 2.5pt solid #F2B93B; padding: 1pt 0 1pt 7pt; margin: 8pt 0 6pt 0; font-weight: bold; }
        p { margin: 0 0 4pt 0; }
    </style>
</head>
<body>
    @include('pdf.letterhead', ['region' => __('brand.region', [], $layout['locale']), 'system' => $layout['system']])
    <h1 class="doc-title">{{ $layout['texts']['title'] }}</h1>
    <div class="code">
        <div class="label">{{ $layout['texts']['receipt'] }}</div>
        <div class="receipt">{{ $layout['receipt'] }}</div>
    </div>
    @if ($layout['tag'] !== null)
        <div class="code code-tag">
            <div class="label">{{ $layout['texts']['tag'] }}</div>
            <div class="tag">{{ $layout['tag'] }}</div>
            <p class="note">{{ $layout['texts']['tag_note'] }}</p>
        </div>
    @endif
    <p class="keep">{{ $layout['texts']['keep'] }}</p>
    <p>{{ $layout['texts']['pin'] }}</p>
    <p>{{ $layout['texts']['never'] }}</p>
    <p>{{ $layout['texts']['open'] }}</p>
    <p>{{ $layout['texts']['lost'] }}</p>
</body>
</html>
