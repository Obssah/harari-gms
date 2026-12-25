# Design system: one flat system for both sites (ADR-0042)

> **Withdrawn on 2026-12-24 (ADR-0043).** This document is kept as the record of ADR-0042 and is not followed.

The rules every citizen page and staff panel follows from December 2026. It keeps the "Jugol" tokens in [`design-tokens.json`](design-tokens.json): no colour, font or size is new. What changes is how they are used: fewer surfaces, no decoration, one main action on a page. The reasons are in the audit, [`ux-audit-2026-12-24.md`](ux-audit-2026-12-24.md).

## 1. Principles
1. **One task on a page.** A page asks one question or does one job, with one primary button. Anything else is a link.
2. **One code to keep.** The citizen keeps the receipt code and their PIN. No other number is shown at the same weight.
3. **Plain words.** Short sentences a 12-year-old can read; the content style guide's terms.
4. **Calm, not decorated.** Flat surfaces, one teal, red only for danger. No patterns, gradients, tilted cards or shadows.
5. **Both sites are one product.** The same tokens, type, focus and components in Blade (`public/css/citizen.css`) and in the panels (`public/css/console.css`).

## 2. Colour
Light theme; the dark theme keeps its token values. Ratios are by the WCAG formula; text needs 4.5:1, large text and control borders 3:1.

| Token | Value | Used for | Contrast |
|---|---|---|---|
| `--teal-900` | `#073F43` | Header and footer band | White on it 11.7:1 |
| `--primary` (`--teal-700`) | `#0B5E63` | Primary button fill, links | 7.5:1 on white; 6.8:1 on the page |
| `--ink` | `#1B2629` | Text | 15.5:1 on white |
| `--ink-2` | `#4D5E63` | Hints, captions | 6.8:1 on white; 6.1:1 on the page |
| `--bg` | `#F6F3EA` | The page | — |
| `--surface` | `#FFFFFF` | Cards, fields | — |
| `--line` / `--line-strong` | `#D8D6CC` / `#87847A` | Card borders / field borders | Field border 3.7:1 (SC 1.4.11) |
| `--red-700` on `--red-100` | `#A61B28` on `#FBE6E7` | Danger strip, errors | 7.5:1 on white; 6.3:1 on its tint |
| `--green-700` on `--green-100` | `#246B30` on `#E3F3E5` | Done, resolved | 5.7:1 |
| `--gold-800` on `--gold-100` | `#7A4E00` on `#FDF1D2` | Warnings, "waiting for you" | 6.4:1 |
| `--sky-700` on `--sky-100` | `#155E8A` on `#E1F1FB` | Information | 6.1:1 |
| `--gold-500` | `#F2B93B` | The mark, and the focus fill. **Never text, and no longer a button fill.** | With `--ink` on it 8.7:1 |

- **One accent.** Teal is the only colour for actions. Gold was the home page's button and is now only the mark and focus, so "gold" always means "you are here".
- **Status is never colour alone:** a tag always has its word.

## 3. Type
- **Fonts:** Noto Sans and Noto Sans Ethiopic, weights 400 and 700, from our own origin. No other weight or font.
- **Scale** (the existing tokens): 13, 15, 16 (body minimum), 19, 24, 30 px. The home heading is 30 px on phones and 38 px from 48rem.
- **Line height:** 1.55 for Latin, 1.7 for Ethiopic. Headings 1.25, and 1.4 in Ethiopic.
- **No letter spacing on Ethiopic,** and no all-capitals labels: Ethiopic has no capitals, so a style that depends on them does not carry across languages.
- **Line length:** text blocks at most 38rem.

## 4. Space, shape, depth
- **Space:** 4, 8, 12, 16, 24, 32, 48 px (`--s1` to `--s7`). Between sections 48 px on wide screens, 32 px on phones.
- **Radius:** 6 px for fields and buttons (`--r-sm`), 10 px for cards (`--r-md`). Pills only for status tags.
- **Depth:** one 1 px line (`--line`). No shadows; `--shadow-1` is retired.
- **Tap targets:** 48 px high on citizen pages (`--tap`), 44 px at least in the panels.

## 5. Focus
A gold fill (`--gold-500`) with a 3 px `--ink` line: under a link, around a button or field. It shows on white, on the page and on the teal band (SC 2.4.7, 2.4.11, 2.4.13). It replaces the brown outline plus halo.

## 6. Components
| Component | Rule |
|---|---|
| **Primary button** | Teal fill, white bold text, 48 px. One on a page. |
| **Secondary button** | 2 px teal border, teal text, same size. For the second most likely action only. |
| **Link** | Teal, underlined always (not on hover only). |
| **Field** | Label above, hint under the label, 2 px `--line-strong` border, 48 px. An optional field says "(optional)" in its label. |
| **Field error** | The message above the field in `--red-700` bold, a 4 px red line at the group's left, the field's border red. With more than one error, an error summary at the top that links to each field. |
| **Choice** (radio, checkbox) | A bordered row, the control 24 px, the description in regular weight under a bold label. |
| **Notice** | A tinted block (sky, gold, green or red tint) with a bold first sentence. No icon tile. |
| **Status tag** | A pill with the word: tint background, its `-700` text. |
| **Steps** | "Step 2 of 5" as text, with a five-part bar. No numbered dots. |
| **Summary list** | For *Check and send* and case facts: label, value, *Change* link. |
| **Card** | White, 1 px line, 10 px radius. Only for a group that needs a border; a page's main content is not in a card. |
| **Table** (panels) | Header in `--ink-2` 13 px bold, rows 1 px apart, status as tags, the first column the link. |
| **Header** | One row on every width: the mark and the name left, the language control right. The danger strip stays above it on citizen pages. |
| **Icon** | Only inside a button or a status line, beside its word, `aria-hidden`. No icon tiles. |

## 7. What does not change
- The tokens' names and values, dark mode, `prefers-contrast: more`, forced colours, print and reduced motion.
- The Content Security Policy: no inline style or script, nothing from another origin.
- The danger strip and the skip link on every citizen page; the staff sign-in notice.
- The site's own mark (the gold tile with the gate arch). The regional emblem still waits for Q02.
- The prototype in `design/prototype/`: it stays as the Gate D record.

## Change on 2026-12-24: the mark is the regional emblem (ADR-0045)

- `<x-citizen.mark>` now renders the regional emblem as an image (`public/img/emblem.svg`, 40 by 40, empty `alt`), not the gold tile with the gate arch. The `.mark-tile`, `.mark-arch`, `.mark-door` and `.mark-star` rules are gone.
- The printed letter's letterhead still draws the gate mark (see ADR-0045).

## Change on 2026-12-25: the printed letterhead carries the emblem (issue #1148; ADR-0045)

- The shared letterhead of the four printed documents (the official letter, the receipt sheet, the paper form, a scheduled report) now sets the regional emblem where the gate mark stood: `public/img/emblem.svg`, inline, 14 mm high, in a 17 mm cell. The region, the system's name and the two rules are unchanged.
- ADR-0045 had left the gate mark there "for now", until the PDF renderer was checked with the emblem's paths. It was checked on 2026-12-25 with the project's own versions (dompdf 3.1.6, php-svg-lib 1.0.2): the emblem from the SVG and from the PNG are the same to the eye at 14 mm and at 80 mm. `tools/emblem/check_pdf.php` makes that page again.
- The gate mark is no longer drawn anywhere.
- On a black-and-white printer the emblem prints in greys; its outlines are black, so it stays readable.
