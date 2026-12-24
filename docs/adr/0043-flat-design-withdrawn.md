# ADR-0043: The flat design system is withdrawn; the next look is chosen from mockups

- **Status:** Accepted (obssa, 2026-12-24). It supersedes ADR-0042.
- **Date:** 2026-12-24
- **Deciders:** Obssa
- **Related:** ADR-0020, ADR-0021, ADR-0042; pull requests #1093, #1096, #1097, #1098; docs/13-ux-design/ux-audit-2026-12-24.md, design-system.md

## Context
- **ADR-0042 was accepted from a description and mockups** on 2026-12-24: one flat system, no pictures, shadows or icon tiles, one action on a page, the filing steps reordered.
- **Two parts were built and deployed to staging the same day:** the header and home page (#1093) and "Is this the right place?" with a plain page frame (#1096). Two more were open and not merged: the filing steps (#1097) and the receipt and track pages (#1098).
- **Obssa looked at staging and rejected it:** "very basic". What was missing, in obssa's words by choice from a list: pictures or illustrations, depth and cards, and colour.
- **Obssa also chose to keep the filing steps in their earlier order:** how to be known first, then what happened, with the check, the PIN and the agreement on one page.
- **What is not in question:** the fix that gives each stylesheet and script an address that changes with its content (#1095), the tokens, the strict Content Security Policy, four languages in two scripts, WCAG 2.2 AA.

## Options considered
| Criterion (weight) | A. Keep the flat system and finish it | B. Withdraw it; the December look stands; the next look is chosen by the owner from mockups before any code | C. Withdraw it and build a richer look straight away, without mockups |
|---|---|---|---|
| C1 Fit (20) | 1 — the owner has seen it and said no | 5 — the owner sees and picks the look before it is built | 3 — may miss a second time |
| C2 Security (15) | 4 | 4 — no new code from outside; the CSP is unchanged | 4 |
| C3 LTS (10) | 4 | 4 | 4 |
| C4 i18n (10) | 5 | 4 — each mockup is shown in Ethiopic script as well | 4 |
| C5 Low bandwidth (10) | 5 — the least CSS | 3 — the December look carries more paint; the next one is held to the budget of ADR-0021 | 3 |
| C6 In-country (10) | 4 | 4 | 4 |
| C7 Local devs (10) | 4 | 4 | 4 |
| C8 Team strength (15) | 4 | 4 | 3 — rework if it misses |
| **Score /100** | **72** | **82** | **71** |

## Decision
- **The flat design system of ADR-0042 is withdrawn.** `design-system.md` stays as the record of it and is not followed.
- **The citizen site goes back to the look of the December refresh** (`citizen-design-refresh.md`): the commits of #1093 and #1096 are reverted in one pull request. The address versions of #1095 stay.
- **The filing steps keep their earlier order.** #1097 and #1098 are closed without merging.
- **The next look is chosen from mockups.** Three clearly different designs are shown to obssa, each with illustrations drawn for this site, cards with depth and more colour, at phone and desktop width and in Ethiopic script. Nothing is built until obssa picks one; that choice gets its own ADR.
- **Rules that bind every mockup:** nothing from another origin, no stock photographs, no regional emblem until Q02 is answered, the site's own gate mark, WCAG 2.2 AA, the speed budget of ADR-0021.

## Consequences
- **Positive:** staging shows a look the owner accepts while the next one is chosen. No more work is built on a look that was not wanted.
- **Negative:**
  - A day of redesign work is set aside. The audit's findings F1 to F12 stay true of the December look and are open again.
  - The reverted pages again offer *File a grievance* and *Track my grievance* twice on the home page, and seven cards on "Is this the right place?".
  - Eight text keys added for the flat pages leave the language files with the revert.
- **Follow-ups:** the three mockups; an ADR for the chosen look; the audit's findings are answered again inside that look.

## Sources
- [WCAG 2.2](https://www.w3.org/TR/WCAG22/) — accessed 2026-12-24
