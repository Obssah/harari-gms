# Citizen site: design refresh (December 2026)

What changed in the look of the citizen site, and why (issue #986). The screens, their order, their texts' meaning and what they do are unchanged; only the presentation moved on. The prototype in `design/prototype/` stays as the Gate D record and was not changed.

## Aims
- A first page that tells a citizen at once what the service is, that it is free and safe, and what to do next.
- One visual language across every citizen page: rounded cards, soft shadows, clear focus rings, a footer that always sits at the bottom.
- Nothing that costs privacy, speed or accessibility: no new colours, no web fonts beyond the local Noto Sans 400 and 700, no images from other sites, no new script.

## What is new
| Part | Change |
|---|---|
| Header | The site's own mark (a gold tile with a Jugol gate arch, `components/citizen/mark.blade.php`) beside the text wordmark. It is **not** the regional emblem, which waits for permission (Q02). Languages as a pill group. |
| Home hero (A01) | A deep teal band with a faint diamond lattice drawn in CSS, a "free public service" label, a larger heading, a gold *File a grievance* button and an outlined *Track my grievance* button, and three promises as small icon lines (no trackers, data stays in Ethiopia, anonymous if you wish). On wide screens a sample receipt card shows what the citizen keeps; it is decoration and hidden from screen readers. |
| Home tasks | The three task cards lift over the hero, each with an icon tile and an arrow. On phones they become compact rows (icon, text, arrow). |
| How it works | New three-step band: tell us what happened, keep your receipt, follow it to the end. |
| Promises | One white card, two columns on wide screens, a green tick per promise. |
| Every page | Larger corner radius and soft shadows on cards, choices, summaries and messages; a 4 px focus ring on fields beside the existing outline; chosen options tinted teal. |
| Emergency (A02b) | Each number card shows a phone icon. |
| Footer | A teal band with the mark, the privacy line and the links; it sits at the bottom on short pages. |

Icons are inline SVG from `components/citizen/icon.blade.php` (stroke, `currentColor`, `aria-hidden`), so they follow the text colour in dark mode, high contrast and forced colours.

## Kept as before
- The structure the tests rely on (task list, links, headings, landmarks), the skip link, the hotline strip and the language switcher's markup.
- Dark mode, `prefers-contrast: more`, forced colours and print: the new layer sits before those blocks, adds its own dark and reduced-motion rules, and the final print block still restores every token.
- Content Security Policy: no inline styles; the lattice and phone icon are `data:` SVGs, which `img-src 'self' data:` already allows.

## Contrast of the new text colours
Checked by the WCAG formula against the darkest and lightest backgrounds each text can sit on.

| Text | On | Ratio |
|---|---|---|
| White at 90 % (hero lead) | `#0B5E63` | 6.43:1 |
| White at 88 % (promise lines) | `#0B5E63` | 6.22:1 |
| White at 75 % (footer region name) | `#073F43` | 7.28:1 |
| `#7A4E00` (receipt card label) | `#FFFDF6` | 7.07:1 |
| `#F2B93B` (hero label, on its own solid pill) | `#073F43` | 6.54:1 |

## New texts
`home.eyebrow`, `home.trust.*`, `home.how*` and `home.sample_code` were added in English and Amharic; Afaan Oromoo and Harari are empty and fall back until the translators fill them.
