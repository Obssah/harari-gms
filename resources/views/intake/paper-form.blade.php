<!DOCTYPE html>
{{-- The printable paper intake form (E05; FM-004; Q130; issue #340). Colours from design-tokens.json (teal-700, ink, ink-2). Drawn by dompdf from PaperIntakeForm; every fixed text comes through __() in the form's language, and each field shows its POST /api/v1/cases key for the clerk who enters it. --}}
<html lang="{{ $layout['locale'] }}">
<head>
    <meta charset="utf-8">
    <title>{{ $layout['texts']['title'] }}</title>
    <style>
        @font-face { font-family: 'Noto Sans'; font-weight: normal; src: url('{{ $fonts }}/NotoSans-Regular.ttf') format('truetype'); }
        @font-face { font-family: 'Noto Sans'; font-weight: bold; src: url('{{ $fonts }}/NotoSans-Bold.ttf') format('truetype'); }
        @font-face { font-family: 'Noto Sans Ethiopic'; font-weight: normal; src: url('{{ $fonts }}/NotoSansEthiopic-Regular.ttf') format('truetype'); }
        @font-face { font-family: 'Noto Sans Ethiopic'; font-weight: bold; src: url('{{ $fonts }}/NotoSansEthiopic-Bold.ttf') format('truetype'); }
        @page { size: a4 portrait; margin: 14mm 14mm 14mm 14mm; }
        body { font-family: 'Noto Sans', 'Noto Sans Ethiopic'; font-size: 10pt; line-height: 1.4; color: #1B2629; }
        .head { border-bottom: 2pt solid #0B5E63; padding-bottom: 5pt; margin-bottom: 8pt; }
        .title { font-weight: bold; font-size: 15pt; color: #0B5E63; }
        .system { font-size: 9pt; color: #4D5E63; }
        .free { font-weight: bold; margin: 0 0 4pt 0; }
        .intro p { margin: 0 0 3pt 0; }
        .section { margin-top: 9pt; page-break-inside: avoid; }
        .question { font-weight: bold; color: #0B5E63; margin-bottom: 3pt; }
        .key { font-family: 'Noto Sans'; font-weight: normal; font-size: 7pt; color: #4D5E63; }
        .hint { font-size: 8pt; color: #4D5E63; }
        .box { display: inline-block; width: 9pt; height: 9pt; border: 0.8pt solid #1B2629; margin-right: 4pt; vertical-align: middle; }
        .line { border-bottom: 0.6pt solid #4D5E63; height: 17pt; }
        table.fields { width: 100%; border-collapse: collapse; }
        .fields td { padding: 2pt 4pt 2pt 0; vertical-align: bottom; }
        .fields td.label { width: 38%; }
        .choices { width: 100%; border-collapse: collapse; }
        .choices td { width: 50%; padding: 1pt 4pt 1pt 0; vertical-align: top; }
        .depth-2 { padding-left: 12pt; }
        .depth-3 { padding-left: 24pt; }
        .office { margin-top: 12pt; border: 1pt solid #0B5E63; padding: 6pt; page-break-inside: avoid; }
        .office .question { margin-bottom: 4pt; }
        .note { font-size: 8pt; color: #4D5E63; margin-top: 6pt; }
    </style>
</head>
<body>
    <div class="head">
        <div class="title">{{ $layout['texts']['title'] }}</div>
        <div class="system">{{ $layout['system'] }}</div>
    </div>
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
