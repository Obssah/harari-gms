<!DOCTYPE html>
{{-- The printable paper intake form (E05; FM-004; Q130; issue #340). The shared letterhead and print styles (pdf/letterhead, pdf/styles; design refresh, part 3). Drawn by dompdf from PaperIntakeForm; every fixed text comes through __() in the form's language, and each field shows its POST /api/v1/cases key for the clerk who enters it. --}}
<html lang="{{ $layout['locale'] }}">
<head>
    <meta charset="utf-8">
    <title>{{ $layout['texts']['title'] }}</title>
    <style>
        @include('pdf.styles')
        @page { size: a4 portrait; margin: 12mm 14mm 13mm 14mm; }
        body { font-size: 10pt; line-height: 1.4; }
        .free { font-weight: bold; color: #073F43; background-color: #DCF1EF; border-radius: 5pt; padding: 5pt 8pt; margin: 0 0 6pt 0; }
        .intro p { margin: 0 0 3pt 0; }
        .section { margin-top: 10pt; page-break-inside: avoid; }
        .question { font-weight: bold; color: #073F43; border-bottom: 0.6pt solid #E0DCCF; padding-bottom: 2pt; margin-bottom: 4pt; }
        .key { font-family: 'Noto Sans'; font-weight: normal; font-size: 7pt; color: #4D5E63; }
        .hint { font-size: 8pt; color: #4D5E63; }
        .box { display: inline-block; width: 9pt; height: 9pt; border: 0.9pt solid #073F43; border-radius: 1.5pt; margin-right: 4pt; vertical-align: middle; }
        .line { border-bottom: 0.6pt solid #4D5E63; height: 17pt; }
        table.fields { width: 100%; border-collapse: collapse; }
        .fields td { padding: 2pt 4pt 2pt 0; vertical-align: bottom; }
        .fields td.label { width: 38%; }
        .choices { width: 100%; border-collapse: collapse; }
        .choices td { width: 50%; padding: 1.5pt 4pt 1.5pt 0; vertical-align: top; }
        .depth-1 { margin-top: 2pt; font-weight: bold; }
        .depth-2 { padding-left: 12pt; }
        .depth-3 { padding-left: 24pt; }
        .office { margin-top: 12pt; border: 1pt dashed #0B5E63; border-radius: 6pt; background-color: #F6F3EA; padding: 7pt 9pt; page-break-inside: avoid; }
        .office .question { border-bottom-color: #C9C3B0; }
        .office .line { border-bottom-color: #0B5E63; }
        .note { font-size: 8pt; color: #4D5E63; margin-top: 8pt; }
    </style>
</head>
<body>
    @include('pdf.letterhead', ['region' => __('brand.region', [], $layout['locale']), 'system' => $layout['system']])
    <h1 class="doc-title">{{ $layout['texts']['title'] }}</h1>
    <div class="intro">
        <p class="free">{{ $layout['texts']['free'] }}</p>
        <p>{{ $layout['texts']['how'] }}</p>
        <p class="hint">{{ $layout['texts']['keys_note'] }}</p>
    </div>

    <div class="section">
        <div class="question">{{ $layout['texts']['identity'] }}</div>
        <div><span class="box"></span><strong>{{ $layout['texts']['anonymous_title'] }}</strong>: {{ $layout['texts']['anonymous'] }}</div>
        <div><span class="box"></span><strong>{{ $layout['texts']['confidential_title'] }}</strong>: {{ $layout['texts']['confidential'] }} <span class="key">{{ $layout['keys']['identity'] }}</span></div>
        <table class="fields">
            @foreach (['name', 'represented', 'contact'] as $field)
                <tr>
                    <td class="label">{{ $layout['texts'][$field] }} <span class="key">{{ $layout['keys'][$field] }}</span></td>
                    <td><div class="line"></div></td>
                </tr>
            @endforeach
            <tr>
                <td class="label">{{ $layout['texts']['contact_channel'] }} <span class="key">{{ $layout['keys']['contact_channel'] }}</span></td>
                <td><span class="box"></span>{{ $layout['texts']['sms'] }} &nbsp; <span class="box"></span>{{ $layout['texts']['email'] }}</td>
            </tr>
        </table>
    </div>

    <div class="section">
        <div class="question">{{ $layout['texts']['category'] }} <span class="key">{{ $layout['keys']['category'] }}</span></div>
        @foreach ($layout['categories'] as $category)
            <div class="depth-{{ $category['depth'] }}" lang="{{ $category['lang'] }}"><span class="box"></span>{{ $category['name'] }}</div>
        @endforeach
    </div>

    <div class="section">
        <div class="question">{{ $layout['texts']['when'] }} <span class="key">{{ $layout['keys']['date'] }}</span></div>
        <table class="fields">
            <tr>
                <td class="label">{{ $layout['texts']['date'] }}</td>
                <td><div class="line"></div></td>
            </tr>
        </table>
    </div>

    <div class="section">
        <div class="question">{{ $layout['texts']['where'] }} <span class="key">{{ $layout['keys']['where'] }}</span></div>
        <table class="choices">
            @foreach (array_chunk($layout['woredas'], 2) as $pair)
                <tr>
                    @foreach ($pair as $woreda)
                        <td lang="{{ $woreda['lang'] }}"><span class="box"></span>{{ $woreda['name'] }}</td>
                    @endforeach
                </tr>
            @endforeach
        </table>
        <table class="fields">
            <tr>
                <td class="label">{{ $layout['texts']['kebele'] }} <span class="key">{{ $layout['keys']['kebele'] }}</span></td>
                <td><div class="line"></div></td>
            </tr>
        </table>
    </div>

    <div class="section">
        <div class="question"><span class="box"></span>{{ $layout['texts']['urgent'] }} <span class="key">{{ $layout['keys']['urgent'] }}</span></div>
    </div>

    <div class="section">
        <div class="question">{{ $layout['texts']['what'] }} <span class="key">{{ $layout['keys']['what'] }}</span></div>
        @for ($i = 0; $i < $layout['lines']; $i++)
            <div class="line"></div>
        @endfor
        <div style="margin-top: 5pt;">
            {{ $layout['texts']['language'] }} <span class="key">{{ $layout['keys']['language'] }}</span>:
            @foreach ($layout['languages'] as $language)
                <span lang="{{ $language['code'] }}"><span class="box"></span>{{ $language['name'] }}</span> &nbsp;
            @endforeach
        </div>
        <table class="fields">
            <tr>
                <td class="label">{{ $layout['texts']['papers'] }}</td>
                <td><div class="line"></div></td>
            </tr>
        </table>
    </div>

    <p class="note">{{ $layout['texts']['privacy'] }}</p>

    <div class="office">
        <div class="question">{{ $layout['texts']['office_use'] }}</div>
        <table class="fields">
            @foreach (['office', 'received_by', 'received_on', 'reference'] as $field)
                <tr>
                    <td class="label">{{ $layout['texts'][$field] }}</td>
                    <td><div class="line"></div></td>
                </tr>
            @endforeach
        </table>
    </div>
</body>
</html>
