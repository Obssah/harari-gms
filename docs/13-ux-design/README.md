# 13 — UX design pack (Gate D: design before anything else)

This pack shows **every page and feature** of the Harari Regional Grievance Management System, so the design can be reviewed before any research or code goes further.

## Open the prototype
Open `design/prototype/index.html` in any modern browser, straight from the folder. No server or internet connection is needed, and no external requests are made.

- **Left panel:** all 97 screens, grouped by area (A citizen web · B mobile app · C staff console · D admin console · E channels & outputs · Z brand sheet), with MVP / v1.1 priority tags.
- **Toolbar:**
  - Language: ሐረሪ · Afaan Oromoo · አማርኛ · English, with Soomaali behind a flag.
  - Calendar: Ethiopian or Gregorian.
  - Citizen web view: phone or desktop.
  - Theme: light or dark.
  - **Translation QA:** highlights draft and fallback strings.
- Every screen has a **Design notes** box listing the features it demonstrates. Buttons inside the screens are clickable and follow the real flow.
- Deep links: `index.html#/am/A15` opens the receipt screen in Amharic.

## Contents
| File | What |
|---|---|
| `screen-index.md` | Generated list of all screens with priorities and features |
| `feature-screen-map.md` | Every brief §2 requirement and §4 feature → screen(s) |
| `information-architecture.md` | Sitemaps and flows (Mermaid) for all four surfaces |
| `brand/` | Emblem SVGs (full, mono, compact app mark, lockups) and the brand guide |
| `design-tokens.json` | "Jugol" palette, type, spacing, light and dark |
| `component-inventory.md` | Component library used by all surfaces |
| `accessibility-notes.md` | WCAG 2.2 AA decisions, contrast table, automated results |
| `content-style-guide.md` | Plain-language rules and the 4-language glossary |
| `ux-audit-2026-12-24.md` | The audit of both sites of 24 December 2026: findings, the proposed filing flow, the order of work |
| `design-system.md` | The one flat design system both sites follow from December 2026 (ADR-0042). Withdrawn by ADR-0043; kept as the record |
| `warm-app-look.md` | The look of the citizen site chosen from three mockups on 24 December 2026 (ADR-0044): what it is made of, its rules, which pages have it |
| `photo-credits.md` | The photographs of Harar on the citizen site (ADR-0045): author, licence, source and changes of each, the rules for adding one, and the sources of what the home page says about Harar |
| `translations/` | **Harari translator kit**: JSON and XLIFF, with English source and Amharic reference |

## Re-run the checks
From `tests/prototype/`:
```bash
npm install
```
```bash
npm run check
```
```bash
npm run axe
```
To rebuild the Harari kit after adding strings: `npm run i18n-kit`. To rebuild the emblem SVGs: `python3 tools/build_emblem.py`.

## Important caveats
- **Emblem:** a modernised redraw of the official emblem (about 90% faithful), with finishing cues from the "Harar – The Living Museum" mark. It is a placeholder until the client supplies the official vector and confirms usage (Q02). Share it only with the review group.
- **Harari text:** it is never machine-invented. Native translators fill the kit. Until then the UI falls back to Amharic (same Ge'ez script).
- **Afaan Oromoo and Amharic** strings are drafts awaiting native review.
- **Staff and admin consoles** are shown in English for review. Every label becomes a translation key in the build.
- All data is synthetic. Phone numbers, contacts and SLA targets are placeholders (see `../00-open-questions.md`).
- **USSD is out of scope** and appears nowhere.
- Citizen site design refresh (issue #986): [`citizen-design-refresh.md`](citizen-design-refresh.md).
- Staff and admin consoles design refresh (issue #1002): [`console-design-refresh.md`](console-design-refresh.md).
