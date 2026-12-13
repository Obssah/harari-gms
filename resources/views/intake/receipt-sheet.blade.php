<!DOCTYPE html>
{{-- The receipt sheet (screen A15; ADR-0017 control 6; threat model §6.1 control 6a; Q201; issue #723). Colours from design-tokens.json (teal-700, ink, ink-2). Drawn by dompdf from ReceiptSheet: the receipt, the notice tag when given, and fixed texts through __() in the sheet's language. Nothing about the case, and no PIN. --}}
<html lang="{{ $layout['locale'] }}">
<head>
    <meta charset="utf-8">
    <title>{{ $layout['texts']['title'] }}</title>
    <style>
        @font-face { font-family: 'Noto Sans'; font-weight: normal; src: url('{{ $fonts }}/NotoSans-Regular.ttf') format('truetype'); }
        @font-face { font-family: 'Noto Sans'; font-weight: bold; src: url('{{ $fonts }}/NotoSans-Bold.ttf') format('truetype'); }
        @font-face { font-family: 'Noto Sans Ethiopic'; font-weight: normal; src: url('{{ $fonts }}/NotoSansEthiopic-Regular.ttf') format('truetype'); }
        @font-face { font-family: 'Noto Sans Ethiopic'; font-weight: bold; src: url('{{ $fonts }}/NotoSansEthiopic-Bold.ttf') format('truetype'); }
        @page { size: a5 portrait; margin: 12mm 12mm 12mm 12mm; }
        body { font-family: 'Noto Sans', 'Noto Sans Ethiopic'; font-size: 10pt; line-height: 1.45; color: #1B2629; }
        .head { border-bottom: 2pt solid #0B5E63; padding-bottom: 5pt; margin-bottom: 10pt; }
        .title { font-weight: bold; font-size: 15pt; color: #0B5E63; }
        .system { font-size: 9pt; color: #4D5E63; }
        .code { border: 1.2pt solid #0B5E63; padding: 8pt; margin-bottom: 8pt; text-align: center; }
        .label { font-size: 9pt; color: #4D5E63; }
        .receipt { font-family: 'Noto Sans'; font-weight: bold; font-size: 17pt; letter-spacing: 1pt; }
        .tag { font-family: 'Noto Sans'; font-weight: bold; font-size: 13pt; letter-spacing: 1pt; }
        .note { font-size: 8.5pt; color: #4D5E63; margin: 2pt 0 0 0; }
        p { margin: 0 0 5pt 0; }
        .strong { font-weight: bold; }
    </style>
</head>
<body>
    <div class="head">
        <div class="title">{{ $layout['texts']['title'] }}</div>
        <div class="system">{{ $layout['system'] }}</div>
    </div>
    <div class="code">
        <div class="label">{{ $layout['texts']['receipt'] }}</div>
        <div class="receipt">{{ $layout['receipt'] }}</div>
    </div>
    @if ($layout['tag'] !== null)
        <div class="code">
            <div class="label">{{ $layout['texts']['tag'] }}</div>
            <div class="tag">{{ $layout['tag'] }}</div>
            <p class="note">{{ $layout['texts']['tag_note'] }}</p>
        </div>
    @endif
    <p class="strong">{{ $layout['texts']['keep'] }}</p>
    <p>{{ $layout['texts']['pin'] }}</p>
    <p>{{ $layout['texts']['never'] }}</p>
    <p>{{ $layout['texts']['open'] }}</p>
    <p>{{ $layout['texts']['lost'] }}</p>
</body>
</html>
