# ADR-0008: Staff + admin console: React SPA (Vite) sharing one design system

> **Superseded by ADR-0022.** Staff and admin consoles are Filament 5 panels on the staff site. This record is kept unchanged below for history.

- **Status:** Superseded by [ADR-0022](0022-staff-admin-console.md) (2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin
- **Related:** ADR-0007, ADR-0010; screens C01–C21, D01–D18

## Context
The staff console is a dense, long-lived working tool: queues, the case workspace with tabs, dialogs for transfer, four-eyes approval and break-glass, plus dashboards. Staff work on office networks behind the WAF, so SEO and first-load speed matter less than interactivity.

The admin console is mostly CRUD (directories, categories, SLA, templates, translations), plus a form builder and a translation editor.

## Options considered
| Criterion (weight) | A. React SPA (Vite + React Router + TanStack Query) | B. Filament 4 (Laravel admin panel) for admin, React for staff | C. Filament for both |
|---|---|---|---|
| C1 Fit (20) | 5 — custom case workspace, keyboard-driven queues | 4 — admin CRUD fast; but two UI stacks | 3 — case workspace and break-glass UX fight the panel model |
| C2 Security (15) | 4 — API-only, token in memory, Keycloak OIDC (ADR-0010) | 4 | 4 |
| C3 LTS (10) | 4 | 4 | 4 |
| C4 i18n (10) | 5 — same keys and ICU messages as citizen web | 3 — two i18n systems | 4 |
| C5 Low bandwidth (10) | 3 — larger bundle; cached after first load | 4 | 4 |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 4 | 4 |
| C8 Team strength (15) | 5 | 5 | 4 |
| **Score /100** | **89** | **83** | **78** |

## Decision
We will build **one React SPA** (Vite) containing both staff and admin areas, gated by role. It will share a component library (`packages/ui`) and translation catalogue with the citizen portal in a single monorepo (pnpm workspaces).

There is no separate admin framework. All writes go through the same API, so audit, ABAC and validation are enforced in one place.

## Consequences
- Positive: one design system (the Gate D "Jugol" tokens), one i18n workflow, one API surface to secure and test.
- Negative: admin CRUD screens take longer than in Filament. Mitigation: a generic, schema-driven list/edit component for simple directories.
- Follow-ups: decide on the component primitives library (e.g. React Aria Components for accessibility) in Phase 1A.

## Sources
- Gate D prototype and component inventory: `docs/13-ux-design/component-inventory.md`
