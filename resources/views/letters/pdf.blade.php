<!DOCTYPE html>
{{-- A letter's PDF (C15, E04; ADR-0026; Q104). Colours from design-tokens.json (teal-700, ink, ink-2). Drawn by dompdf from the issued content; every fixed text goes through __() in the letter's language. --}}
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <title>{{ $reference }}</title>
    <style>
        @font-face { font-family: 'Noto Sans'; font-weight: normal; src: url('{{ $fonts }}/NotoSans-Regular.ttf') format('truetype'); }
        @font-face { font-family: 'Noto Sans'; font-weight: bold; src: url('{{ $fonts }}/NotoSans-Bold.ttf') format('truetype'); }
        @font-face { font-family: 'Noto Sans Ethiopic'; font-weight: normal; src: url('{{ $fonts }}/NotoSansEthiopic-Regular.ttf') format('truetype'); }
        @font-face { font-family: 'Noto Sans Ethiopic'; font-weight: bold; src: url('{{ $fonts }}/NotoSansEthiopic-Bold.ttf') format('truetype'); }
        @page { margin: 20mm 18mm 22mm 18mm; }
        body { font-family: 'Noto Sans', 'Noto Sans Ethiopic'; font-size: 11pt; line-height: 1.55; color: #1B2629; }
        .head { border-bottom: 2pt solid #0B5E63; padding-bottom: 6pt; margin-bottom: 14pt; }
        .state { font-weight: bold; font-size: 13pt; color: #0B5E63; }
        .system { font-size: 10pt; color: #4D5E63; }
        .meta { font-size: 10pt; margin-bottom: 14pt; }
        p { margin: 0 0 9pt 0; }
        .note { font-size: 8.5pt; color: #4D5E63; }
        .check { margin-top: 18pt; border-top: 0.75pt solid #9db3b6; padding-top: 8pt; font-size: 8.5pt; color: #4D5E63; }
        .check td { vertical-align: top; }
        .code { font-weight: bold; font-size: 10pt; color: #1B2629; letter-spacing: 1pt; }
        .hash { font-size: 7pt; word-wrap: break-word; }
    </style>
</head>
<body>
    <div class="head">
        <div class="state">{{ __('letter.pdf.state', [], $locale) }}</div>
        <div class="system">{{ __('brand.system', [], $locale) }}</div>
    </div>
    <div class="meta">
        <div>{{ __('letter.pdf.reference', ['reference' => $reference], $locale) }}</div>
        <div>{{ __('letter.pdf.date', ['date' => $dateText], $locale) }}</div>
    </div>
    @foreach ($paragraphs as $paragraph)
        <p lang="{{ $paragraph['lang'] }}">{{ $paragraph['text'] }}@if ($paragraph['note'] !== null) <span class="note">{{ $paragraph['note'] }}</span>@endif</p>
    @endforeach
    <table class="check">
        <tr>
            <td style="width: 32mm;"><img src="{{ $qr }}" style="width: 28mm; height: 28mm;" alt=""></td>
            <td>
                <div>{{ __('letter.pdf.check', ['url' => $checkUrl], $locale) }}</div>
                <div class="code">{{ $code }}</div>
                <div class="hash">{{ __('letter.pdf.hash', ['hash' => $sha256], $locale) }}</div>
            </td>
        </tr>
    </table>
</body>
</html>
