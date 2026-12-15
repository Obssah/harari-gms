{{-- The shared print styles (design refresh, part 3): the bundled Noto fonts and the letterhead. Colours from design-tokens.json: teal-900 #073F43, teal-700 #0B5E63, gold-500 #F2B93B, gold-800 #7A4E00, ink #1B2629, ink-2 #4D5E63, line #E0DCCF, sand #F6F3EA. --}}
@font-face { font-family: 'Noto Sans'; font-weight: normal; src: url('{{ $fonts }}/NotoSans-Regular.ttf') format('truetype'); }
@font-face { font-family: 'Noto Sans'; font-weight: bold; src: url('{{ $fonts }}/NotoSans-Bold.ttf') format('truetype'); }
@font-face { font-family: 'Noto Sans Ethiopic'; font-weight: normal; src: url('{{ $fonts }}/NotoSansEthiopic-Regular.ttf') format('truetype'); }
@font-face { font-family: 'Noto Sans Ethiopic'; font-weight: bold; src: url('{{ $fonts }}/NotoSansEthiopic-Bold.ttf') format('truetype'); }
body { font-family: 'Noto Sans', 'Noto Sans Ethiopic'; color: #1B2629; }
table.lh { width: 100%; border-collapse: collapse; }
.lh td { vertical-align: middle; padding: 0; }
.lh-mark { width: 13mm; }
.lh-mark img { width: 10.5mm; height: 10.5mm; }
.lh-region { font-size: 7.5pt; font-weight: bold; letter-spacing: 1.4pt; text-transform: uppercase; color: #7A4E00; }
.lh-system { font-size: 12.5pt; font-weight: bold; color: #073F43; line-height: 1.2; }
.lh-aside { text-align: right; font-size: 8.5pt; line-height: 1.5; color: #4D5E63; }
.lh-rule { margin-top: 5pt; height: 1.6pt; background-color: #0B5E63; }
.lh-rule-gold { margin-top: 1.2pt; margin-bottom: 12pt; height: 0.8pt; background-color: #F2B93B; }
.doc-title { font-size: 16pt; font-weight: bold; color: #073F43; line-height: 1.25; margin: 0 0 8pt 0; }
.eyebrow { font-size: 7.5pt; font-weight: bold; letter-spacing: 1pt; text-transform: uppercase; color: #4D5E63; }
