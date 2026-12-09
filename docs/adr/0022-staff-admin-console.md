# ADR-0022: Staff and admin console: Filament 5 panels on the staff site

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09). **Supersedes ADR-0008.**
- **Date:** 2026-12-09
- **Deciders:** Obssa
- **Related:** ADR-0001, ADR-0003, ADR-0019, ADR-0020, ADR-0023; screens C01–C21, D01–D18
- **Erratum (2026-12-09):** the screen numbers in the Decision are wrong. The screen index has the identity unseal break-glass page as **C12** (C15 is the letter generator), and the executive dashboard as **C17** (C18 is the office scorecards). The decision itself does not change. Found in the staff console map review (#33).

## Context
The staff console is a long-lived working tool. It has:
- queues
- the case workspace with tabs
- dialogs for transfer, four-eyes approval and break-glass
- dashboards

The admin console is mostly CRUD, plus a form builder and a translation editor.

ADR-0008 chose a React SPA (89) over Filament for both (78). It marked Filament down on C1, because "the case workspace and break-glass UX fight the panel model". **What has changed:**
1. The team runs two Filament 5 sites today (ADR-0019). Those sites already have resources, custom pages, MFA, permissions and a translation editor. That is evidence that the panel model handles custom pages well.
2. Obssa decided (2026-12-09) that staff screens **follow Filament's layout and components**, branded with the Gate D "Jugol" tokens. They do not need to match the Gate D mock-ups pixel for pixel. The mock-ups stay the reference for content, fields and flows.
3. The citizen site is now Blade (ADR-0021), so a React SPA would be the only React web code in the system.

## Options considered
| Criterion (weight) | A. Filament 5: staff and admin panels, custom pages for the case workspace | B. React SPA (ADR-0008) | C. Plain Blade + Livewire, no panel framework |
|---|---|---|---|
| C1 Fit (20) | 5 — tables, filters, forms, actions, notifications ready-made; custom pages for the workspace and break-glass | 4 — everything hand-built; a second UI stack | 3 — tables, filters and forms hand-built |
| C2 Security (15) | 4 — server-rendered, no API tokens in the browser; but Filament queries models directly, so policies and RLS must hold (see Decision) | 4 | 4 |
| C3 LTS (10) | 4 | 4 | 4 |
| C4 i18n (10) | 4 — Filament is translatable; Ge'ez fonts through the theme | 4 — now a separate i18n system from the server | 4 |
| C5 Low bandwidth (10) | 4 | 3 — large bundle | 4 |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 4 | 4 |
| C8 Team strength (15) | 5 — in production use by the team | 4 | 4 |
| **Score /100** | **89** | **80** | **78** |

## Decision
We will build the staff and admin consoles as **two Filament 5 panels** (`staff` and `admin`) that load **only on the staff site** (ADR-0020).

**Layout and brand**
- A Filament theme carries the Jugol tokens, self-hosted Noto Sans and Noto Sans Ethiopic, and the GMS mark.
- Standard Filament resources for directories, categories, SLA policies, templates and the referral directory (D01–D18).
- **Custom Filament pages** for:
  - the case workspace (C05–C07)
  - triage
  - four-eyes approval
  - identity unseal break-glass (C15)
  - the executive dashboard (C18)

**Data access rules** (Filament talks to Eloquent models, not to our REST API):
1. **Policies on every resource and action.** A resource without a policy fails CI (architecture test).
2. **Writes go through actions.** Filament forms and actions call the same application actions as the API and the citizen site. They never call `Model::create()`, `update()` or `delete()` directly. Actions write the audit log and enforce four-eyes and step-up. An architecture test enforces this.
3. **Conflict-of-interest exclusion** is applied three times:
   - in a global query scope
   - in the policy
   - in PostgreSQL row-level security for the `gms_staff` role (ADR-0003)

   The "official never sees own case" leak tests run against all three.
4. **No bulk export or bulk delete** unless an action exists for it, with step-up and audit.
5. **Sensitive fields** are never shown in table columns or global search; they appear only behind an audited "reveal" action. Sensitive fields include identity, contact details and evidence names.

**Ported from the portals** (ADR-0019): the translation editor, coverage widgets, health page and Filament calendar-date component.

## Consequences
- **Positive:**
  - Admin CRUD is days of work instead of weeks.
  - One server-rendered stack for both sites.
  - The team already knows Filament's upgrade path.
- **Negative / risks:**
  - Filament's direct model access is the main data-leak risk. Mitigation: the four rules above, plus RLS as the backstop, plus the leak tests.
  - Staff screens will look like Filament, not exactly like the Gate D mock-ups. Accepted by Obssa.
  - Filament uses Livewire, so staff pages make server round trips. Acceptable on office networks (Q26).
- **Follow-ups:**
  - Phase 1A: screen-by-screen mapping of C01–C21 and D01–D18 to Filament resources or custom pages (`docs/02-design/staff-console-map.md`).
  - Phase 1B: the architecture tests (policy per resource; no direct model writes).

## Sources
- ADR-0008 (superseded).
- Review of the two Harari portals' Filament 5 code (ADR-0019).
