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
