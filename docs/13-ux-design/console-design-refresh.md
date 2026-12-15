# Staff and admin consoles: design refresh (December 2026)

What changed in the look of the staff console (`/` on the staff host) and the admin console (`/admin`), and why. The pages, their order, what each one shows and what each action does are unchanged; only the presentation moved on. The citizen site's refresh is in [`citizen-design-refresh.md`](citizen-design-refresh.md); this one brings the consoles into the same Jugol language.

## Aims
- One family: a member of staff who has seen the citizen site should recognise the console at once (teal band, gold mark, sand paper).
- Calm and dense enough for a working day: no decoration on data, clear headings, a strong "you are here" in the sidebar.
- Nothing that costs privacy, speed or the security rules: no web fonts from a CDN, no build step, no new scripts, nothing from another site, the staff CSP unchanged.

## Part 1: the shared theme (issue #1002)
| Part | Change |
|---|---|
| Colours | `App\Filament\Support\ConsoleTheme::colors()` gives Filament full 50–950 ramps: primary teal (teal-700 `#0B5E63` at 600, teal-900 at 800), warm sand grays (page `#F6F3EA` at 50, ink-2 at 600, the dark surfaces at 900–950), coffee-berry red, emblem green, gear gold and sky. Before, `Color::hex('#0B5E63')` made a palette whose 600 shade failed white text, so Filament fell back to a light cyan button with dark text. |
| Fonts | Noto Sans and Noto Sans Ethiopic, 400 and 700, from `public/fonts` (the citizen site's files). |
| Brand | The site's own mark (`x-citizen.mark`, the gold-gate arch) with "Harari Region" above "Grievance Management" and a **Staff** or **Admin** tag (`resources/views/filament/brand.blade.php`). It is **not** the regional emblem, which waits for permission (Q02). |
| Top bar | Teal-900 with a 3 px gold line along the top, as the citizen header; the avatar wears a gold ring. |
| Sidebar | Sand-50 paper with a hairline edge; the current page is a teal-100 tab with a teal-700 bar and bold teal-900 label. |
| Page | A soft sand light behind the page heading, fading out under the first card; headings in teal-900. |
| Cards and tables | 16 px corners, a hairline ring and a soft teal-tinted shadow; card headers and table headers on sand-50; table headers in small capitals. Badges are pills, buttons and inputs 10 px corners. |
| Sign-in, MFA, invitation | A teal-900 page with three thin arches rising from the foot (the gold one innermost), drawn with CSS gradients; the card has a gold top edge, the mark centred, and under the form: "For authorised staff only. Every sign-in is recorded in the audit log." (true since the sign-in audit events of 1B-3.6b). |
| Dark | Under Filament's `.dark` class: a darker teal bar, a deep teal-black sidebar and page from the same gray ramp, a teal tab for the current page, light headings. |
| Print | The top bar and sidebar are hidden; cards print with a plain grey rule. |

### How it is built
- `public/css/console.css` is a plain stylesheet, committed, loaded by a `panels::head.end` render hook after Filament's own CSS. Filament's rules sit in cascade layers, so the unlayered rules win with no `!important`.
- Button colours are never set in the stylesheet: Filament picks a button's shade by contrast from the ramps, which is why the ramps carry the colours (tested in `tests/Staff/ConsoleThemeTest.php`).
- Both panel providers call `ConsoleTheme::apply($panel, 'staff' | 'admin')`; nothing else in the panels changed (MFA, guards, middleware, pages).
- The staff CSP (`style-src 'self' 'unsafe-inline'`, `font-src 'self'`) already allows a same-site stylesheet and fonts.

### Contrast
Checked by the WCAG formula.

| Text | Colours | Ratio |
|---|---|---|
| Brand name on the top bar | `#FFFFFF` on `#073F43` | 11.66 |
| "Harari Region" on the top bar | `#F2B93B` on `#073F43` | 6.54 |
| Top bar icons | `#DCF1EF` on `#073F43` | 9.92 |
| Staff / Admin tag (light) | `#7A4E00` on `#FDF1D2` | 6.41 |
| Sidebar label | `#4D5E63` on `#FFFDF6` | 6.66 |
| Current page label | `#073F43` on `#DCF1EF` | 9.92 |
| Page heading on the sand light | `#073F43` on `#FBF4D8` | 10.57 |
| Table header | `#4D5E63` on `#FFFDF6` | 6.66 |
| Sign-in note | `#4D5E63` on `#FFFFFF` | 6.78 |
| Primary button | `#FFFFFF` on `#0B5E63` | 7.51 |
| Dark: sidebar label | `#A9BBB9` on `#102024` | 8.37 |
| Dark: current page label | `#B5E2DE` on `#193538` | 9.27 |
| Dark: "Harari Region" | `#F2B93B` on `#052E31` | 8.17 |
| Dark: page heading | `#EAF1EF` on `#0C1719` | 15.91 |

Every 600 shade but warning keeps white text at 4.5:1 or better (red 7.48, green 6.52, sky 7.00, gray 6.78); warning buttons use gold-500 with dark text (9.35), as the citizen site's gold button.

## Part 2: the custom pages (issue #1004)
The consoles' 50 own page views (18 staff views in `resources/views/filament/pages`, such as My work, queues, search, the case page, the notification centre and the executive dashboard; 32 admin views in `resources/views/filament/admin/pages`, such as system health, audit integrity, the translation editor and SLA policies; all built on `<x-filament::section>`) are written in Blade with Tailwind class names: `grid`, `sm:grid-cols-2`, `text-sm`, `sr-only`, `border`, `space-y-4` and so on. Filament's prebuilt CSS ships none of these utilities, so until now those pages had no layout at all: the case page's facts ran down the page as one column of bare text, and tables had no rules.

| Part | Change |
|---|---|
| Utility layer | `public/css/console.css` now carries the 50 or so utility classes those views use, each with the meaning Tailwind gives it (`sm:` from 40 rem), and their dark variants. The views did not change; the class names they already had now work. |
| Facts | A definition list (`dl.grid`) inside a card becomes a grid of sand tiles: the term in small capitals over the value. The case page's "Where the case is", "What to see first", "Who has it" and "How it was filed" read at a glance. |
| Plain tables | A table inside a card (not a Filament table) gets the same sand header in small capitals as the Filament tables, row rules and a sand row on hover. |
| Links in cards | Teal-700, bold, underlined, so a case reference reads as a link. |
| Item cards | The bordered list items (messages, tasks, notes, holds) sit on the card surface with a hairline shadow. |
| My work queues | Each queue is a tile: the number large, the name under it. A queue that holds cases is teal with a teal top edge; "At risk or breached", "Escalated to me" and "On hold, review due" turn gold when they hold any. The sentence "Triage: 5" stays for screen readers (`sr-only`); the tile's number and name are hidden from them so it is read once. |
| Case page actions | Up to twenty header actions used to be twenty solid teal buttons. Now only the simple state changes the case allows next (start triage, accept, resume and the like) stay solid; every other action is an outlined button (`CasePage::quieter()`), so the next step stands out. |

Nothing changed in what any page shows or does; `tests/Staff/MyWorkPageTest.php` and `tests/Staff/CasePageTest.php` check the tiles and the outlined actions.

### Contrast
| Text | Colours | Ratio |
|---|---|---|
| Tile number | `#073F43` on `#FFFDF6` | 11.46 |
| Tile number, busy | `#073F43` on `#DCF1EF` | 9.92 |
| Tile number, alert | `#7A4E00` on `#FDF1D2` | 6.41 |
| Tile name | `#4D5E63` on `#FFFDF6` / `#DCF1EF` / `#FDF1D2` | 6.66 / 5.77 / 6.04 |
| Fact term | `#4D5E63` on `#FFFDF6` | 6.66 |
| Fact value | `#1B2629` on `#FFFDF6` | 15.22 |
| Link in a card | `#0B5E63` on `#FFFFFF` / `#FFFDF6` | 7.51 / 7.38 |
| Dark: link | `#84CFCB` on `#15252A` | 8.85 |
| Dark: tile name and fact term | `#A9BBB9` on `#1C2C30` | 7.23 |
| Dark: tile number | `#EAF1EF` on `#1C2C30` / busy `#1D3A3D` | 12.62 / 10.63 |
| Dark: alert number | `#F2B93B` on `#2B342C` | 7.22 |

## Part 3: the printed documents (issue #1006)
The four PDFs that dompdf draws now share one letterhead (`resources/views/pdf/letterhead.blade.php`) and one set of print styles (`resources/views/pdf/styles.blade.php`). The documents are the official letter (C15), the desk receipt sheet (A15), the paper intake form (E05) and the monthly report (C19). What each one says, its languages, its fonts and its paper size do not change.

| Part | Change |
|---|---|
| Letterhead | The site's own mark (gold tile, teal arch), drawn as an inline SVG image so dompdf reads no file; the region in small capitals (gold-800) over the system's name (teal-900); a 1.6 pt teal rule over a 0.8 pt gold one. On the letter, the region line is the State's full name, and the reference and date sit on the right. It is **not** the regional emblem, which waits for permission (Q02). |
| Paper | White, with colour only in thin rules, the mark and small panels, so a kebele office printing forms in bulk spends little toner. Every text stays readable when printed in grey. |
| Letter | More air between paragraphs; the check panel (QR code, check code, content fingerprint) is a sand panel that never breaks across pages; a gold-ruled footer on every page names the system and the check code. |
| Receipt sheet | The receipt in a rounded teal box, the notice tag in a gold box, "keep this paper safe" behind a gold bar; still one A5 page in English and Amharic. |
| Paper form | A teal "free of charge" banner, section headings with a hairline, rounded tick boxes, top-level categories in bold and the "for office use" box as a dashed sand panel. The field keys for the clerk stay as they were. |
| Monthly report | Sand table header in small capitals with a teal rule, office names in bold teal, alternate rows on sand-50, notes under a gold hairline. |

`tests/Database/PrintLetterheadTest.php` checks the letterhead and that all four documents use it; the documents' own tests are unchanged except that the letter's test now finds the QR code by its cell, since the mark is the page's other SVG image.

### Contrast (on paper)
| Text | Colours | Ratio |
|---|---|---|
| Region line | `#7A4E00` on `#FFFFFF` | 7.20 |
| System name, titles | `#073F43` on `#FFFFFF` | 11.66 |
| Body text | `#1B2629` on `#FFFFFF` | 15.49 |
| Notes, labels | `#4D5E63` on `#FFFFFF` | 6.78 |
| Check panel, table header, office box | `#4D5E63` / `#073F43` on `#F6F3EA` | 6.11 / 10.51 |
| "Free of charge" banner | `#073F43` on `#DCF1EF` | 9.92 |
| Notice tag box | `#073F43` / `#4D5E63` on `#FDF1D2` | 10.38 / 6.04 |
