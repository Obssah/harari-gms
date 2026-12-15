<!DOCTYPE html>
{{-- A letter's PDF (C15, E04; ADR-0026; Q104). The shared letterhead and print styles (pdf/letterhead, pdf/styles; design refresh, part 3). Drawn by dompdf from the issued content; every fixed text goes through __() in the letter's language. --}}
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <title>{{ $reference }}</title>
    <style>
        @include('pdf.styles')
        @page { margin: 18mm 20mm 24mm 20mm; }
        body { font-size: 11pt; line-height: 1.6; }
        .body { margin-top: 6pt; }
        p { margin: 0 0 10pt 0; }
        .note { font-size: 8.5pt; color: #4D5E63; }
        table.check { width: 100%; margin-top: 20pt; border-collapse: collapse; background-color: #F6F3EA; border-radius: 6pt; page-break-inside: avoid; }
        .check td { vertical-align: middle; padding: 8pt 10pt; font-size: 8.5pt; line-height: 1.5; color: #4D5E63; }
        .check td.qr { width: 30mm; padding-right: 0; }
        .check img { width: 27mm; height: 27mm; background-color: #FFFFFF; }
        .code { font-weight: bold; font-size: 12pt; color: #073F43; letter-spacing: 1.5pt; margin: 2pt 0 3pt 0; }
        .hash { font-size: 6.5pt; word-wrap: break-word; color: #4D5E63; }
        .foot { position: fixed; bottom: -14mm; left: 0; right: 0; border-top: 0.6pt solid #F2B93B; padding-top: 3pt; font-size: 7.5pt; color: #4D5E63; }
    </style>
</head>
<body>
    <div class="foot">{{ __('brand.system', [], $locale) }} · {{ $code }}</div>
    @include('pdf.letterhead', [
        'region' => __('letter.pdf.state', [], $locale),
        'system' => __('brand.system', [], $locale),
        'aside' => [__('letter.pdf.reference', ['reference' => $reference], $locale), __('letter.pdf.date', ['date' => $dateText], $locale)],
    ])
    <div class="body">
        @foreach ($paragraphs as $paragraph)
            <p lang="{{ $paragraph['lang'] }}">{{ $paragraph['text'] }}@if ($paragraph['note'] !== null) <span class="note">{{ $paragraph['note'] }}</span>@endif</p>
        @endforeach
    </div>
    <table class="check">
        <tr>
            <td class="qr"><img src="{{ $qr }}" alt=""></td>
            <td>
                <div>{{ __('letter.pdf.check', ['url' => $checkUrl], $locale) }}</div>
                <div class="code">{{ $code }}</div>
                <div class="hash">{{ __('letter.pdf.hash', ['hash' => $sha256], $locale) }}</div>
            </td>
        </tr>
    </table>
</body>
</html>
