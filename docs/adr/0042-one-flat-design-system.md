# ADR-0042: One flat design system for both sites, on the existing tokens

- **Status:** Superseded by ADR-0043 (obssa, 2026-12-24). Accepted earlier the same day.
- **Date:** 2026-12-24
- **Deciders:** Obssa
- **Related:** ADR-0020, ADR-0021, ADR-0022; issues #986, #988; docs/13-ux-design/design-system.md, ux-audit-2026-12-24.md, design-tokens.json, content-style-guide.md

## Context
- **The citizen site was restyled in December 2026** (issues #986, #988; `citizen-design-refresh.md`): a patterned teal hero, raised cards with soft shadows, icon tiles, a gold main button. The staff panels have their own refresh (`console-design-refresh.md`).
- **Obssa reviewed staging on 2026-12-24** and found it not yet clean and modern, with elements that still confuse. The audit of that day (`ux-audit-2026-12-24.md`) lists twelve findings: actions offered twice, a first page before filing with eleven choices, a receipt with three numbers, decoration that pushes content down on phones.
- **The tokens are sound:** every text colour passes WCAG 2.2 AA, the fonts are local, dark mode and forced colours work. What needs deciding is how they are used, on both sites, as one system.
- **Constraints that stay:** the strict Content Security Policy (no inline style or script, nothing from another origin), the 3G speed budget of ADR-0021, four languages in two scripts, and no build step for the citizen stylesheet.

## Options considered
| Criterion (weight) | A. Keep the December refresh and fix findings one by one | B. One flat system on the existing tokens, for both sites, with its rules written down | C. Adopt an outside design system or framework (GOV.UK Frontend, USWDS or a utility framework) |
|---|---|---|---|
| C1 Fit (20) | 2 — the owner has seen it and asked for more than fixes | 5 — answers the audit: one task on a page, no decoration, both sites alike | 3 — a known standard, but another government's look or a generic one, and the pages would be rebuilt around it |
| C2 Security (15) | 4 | 4 — no new code from outside; the CSP is unchanged | 3 — third-party CSS and script, and a build chain to keep patched |
| C3 LTS (10) | 4 | 4 | 3 — tied to the framework's releases |
| C4 i18n (10) | 4 | 5 — rules written for Ethiopic: no capitals-only labels, no letter spacing, its own line height | 3 — not designed for Ethiopic; would need the same rules on top |
| C5 Low bandwidth (10) | 3 — the lattice, shadows and hero art are bytes and paint for no content | 5 — less CSS than today | 3 — a larger stylesheet, or a build step to trim it |
| C6 In-country (10) | 4 | 4 | 4 |
| C7 Local devs (10) | 4 | 4 — plain CSS and Blade, one document to read | 3 — one more tool to learn |
| C8 Team strength (15) | 4 | 4 | 3 |
| **Score /100** | **70** | **88** | **62** |

## Decision
Both sites follow one design system, written in `docs/13-ux-design/design-system.md`:

- **The tokens stay** (`design-tokens.json`): no new colour, font or size.
- **Flat:** no patterns, gradients, shadows or tilted art. A white card with a 1 px line only where a group needs a border.
- **One primary action on a page,** in teal. Gold is the mark and the focus fill only.
- **One focus style** on both sites: a gold fill with a dark 3 px line.
- **One header row** on every width, with a labelled language control.
- **Icons only beside words,** inside a button or a status line.
- **The filing flow is reordered** as the audit's §3 sets out: what happened first, the name question third, the PIN on its own page, one code on the receipt.
- **It is built one area at a time,** each in its own pull request, in the audit's §4 order. Each pull request first looks at its screens in every language with text, at 360, 768 and 1280 px.

## Consequences
- **Positive:** a first-time citizen meets one question at a time and one code to keep. Both sites read as one product. Less CSS is sent.
- **Negative:**
  - The December refresh's hero art, lattice and task cards are removed a few weeks after they were made.
  - New and reworded texts need English and Amharic now, and Afaan Oromoo and Harari from the translators later. Until then those two fall back to English for the new keys.
  - Reordering the filing steps changes `FilingWizard` and its tests, not only the views.
  - The Gate D prototype no longer looks like the site. It stays as the record of Gate D and is not updated.
- **Follow-ups:** `citizen-design-refresh.md` and `console-design-refresh.md` stay as the record of December; each redesign pull request appends to the audit's §5 what it found and changed.

## Sources
- [WCAG 2.2](https://www.w3.org/TR/WCAG22/) — accessed 2026-12-24
- [GOV.UK Design System: Question pages](https://design-system.service.gov.uk/patterns/question-pages/), [Check answers](https://design-system.service.gov.uk/patterns/check-answers/), [Confirmation pages](https://design-system.service.gov.uk/patterns/confirmation-pages/), [Focus states](https://design-system.service.gov.uk/get-started/focus-states/) — accessed 2026-12-24
- [GOV.UK Service Manual: Structuring forms](https://www.gov.uk/service-manual/design/form-structure) — accessed 2026-12-24
- [Nielsen Norman Group: 10 usability heuristics](https://www.nngroup.com/articles/ten-usability-heuristics/) — accessed 2026-12-24
