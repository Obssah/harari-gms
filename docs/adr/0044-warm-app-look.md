# ADR-0044: The citizen site takes the warm app look chosen from the mockups

- **Status:** Accepted (obssa, 2026-12-24)
- **Date:** 2026-12-24
- **Deciders:** Obssa
- **Related:** ADR-0020, ADR-0021, ADR-0043; issue #1100; docs/13-ux-design/warm-app-look.md, ux-audit-2026-12-24.md

## Context
- **ADR-0043 withdrew the flat design** and said the next look is chosen by the owner from mockups, before any code.
- **Three mockups were shown on 2026-12-24,** each with the home page and "Is this the right place?" at desktop and phone width and the home page in Amharic:
  - A, warm and illustrated: a deep teal hero with a drawn city-gate scene, gold buttons, illustrated step cards, a gold rights banner.
  - B, bold colour blocks: a gold hero, hard-edged cards, large numerals.
  - C, modern app look: a light gradient, a floating header, a phone showing a grievance being followed, floating cards, a grid of rounded cards.
- **Obssa chose A mixed with C:** "go with the warm and illustrated one and also I like option C, mix A and C".
- **A merged mockup was made first,** so the build has one target: A's teal hero, scene, gold and illustrated steps, with C's floating header, phone, floating cards and card grid.
- **What obssa asked of any new look** (ADR-0043): pictures, depth and cards, more colour; the filing steps keep their order.

## Options considered
| Criterion (weight) | A. Build option A alone | B. Build the mix of A and C the owner asked for | C. Build option C alone |
|---|---|---|---|
| C1 Fit (20) | 4 — the owner liked it, and asked for more | 5 — it is what the owner asked for | 3 — the owner named A first |
| C2 Security (15) | 4 — pictures drawn in the page, no new origin, no script | 4 — the same | 4 — the same |
| C3 LTS (10) | 4 | 4 | 4 |
| C4 i18n (10) | 4 | 4 — the phone and cards show the site's own translated words | 4 |
| C5 Low bandwidth (10) | 3 — about 3 KB of drawing in the home page | 3 — the same, and a phone drawn in CSS | 3 |
| C6 In-country (10) | 4 | 4 | 4 |
| C7 Local devs (10) | 4 | 4 — plain Blade and CSS, no build step | 4 |
| C8 Team strength (15) | 4 | 4 | 4 |
| **Score /100** | **78** | **82** | **74** |

## Decision
- **The citizen site takes the mix of A and C,** as shown on the design canvas page "Chosen: A + C". `docs/13-ux-design/warm-app-look.md` describes it.
- **From A:** the deep teal hero with a gold glow; the drawn scene of a city gate, a wall, painted houses and a person writing on a phone; gold main buttons; a card for each step with its picture; coloured icon tiles; the gold rights banner.
- **From C:** the header as one raised bar with a language menu; a phone showing a grievance being followed, with the stage names the track page uses; floating cards for the receipt code and "anonymous if you wish"; the promises as a grid of rounded cards, two in colour; larger corner radii and softer, deeper shadows.
- **It is built one area at a time.** First the header, the home page and "Is this the right place?" (issue #1100); then the filing steps, the receipt and track pages, and the information pages.
- **The filing steps keep their order** (ADR-0043). A visual change does not move a step.
- **Rules that bind every page of it:**
  - pictures are drawn for this site and sit in the page as SVG; no stock photographs, nothing from another origin;
  - no regional emblem until Q02 is answered; the scene shows no real building; the site's own gate mark stays;
  - no inline style or script: the citizen Content Security Policy is unchanged;
  - a picture is decorative and hidden from screen readers; sample codes and references in it are not real;
  - WCAG 2.2 AA contrast for text; dark mode, more-contrast, forced-colour and print still work;
  - the language menu opens with the browser's own `details` element, so it works with no script; the site's script only closes it on Escape or a press outside (audit finding F13).

## Consequences
- **Positive:**
  - The owner sees the look they chose, built from a mockup they saw first.
  - The home page shows what the service does before a word is read: write, keep a receipt, follow the case.
  - *File a grievance* and *Track my grievance* are offered once on the home page, not twice (audit finding F1).
- **Negative:**
  - The home page carries more markup: the scene and four small pictures. It stays inside the speed budget of ADR-0021, which counts scripts.
  - The three task cards leave the home page. Their short texts for file and track are no longer shown; the keys stay in the language files.
  - The language list is one tap further away: it opens from a button with the current language's name. Each language is still named in its own script.
  - Pages not yet restyled share the new header, radii and shadows, and otherwise keep the December look until their turn.
- **Follow-ups:** the filing steps, receipt, track and information pages in this look; the audit's other findings inside it; a human translation of `home.rights_go` for Afaan Oromoo and Harari.

## Sources
- [WCAG 2.2](https://www.w3.org/TR/WCAG22/) — accessed 2026-12-24
- [HTML: the details element](https://html.spec.whatwg.org/multipage/interactive-elements.html#the-details-element) — accessed 2026-12-24
