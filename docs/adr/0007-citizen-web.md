# ADR-0007: Citizen web portal: Next.js (server-rendered PWA)

> **Superseded by ADR-0021.** The citizen site is server-rendered Laravel Blade, reusing parts ported from the Harari portals (ADR-0019). This record is kept unchanged below for history.

- **Status:** Superseded by [ADR-0021](0021-citizen-web.md) (2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin
- **Related:** ADR-0001, ADR-0008; prototype `design/prototype/`; screens A01–A30

## Context
The citizen portal must:
- work on low-end Android phones over slow or intermittent mobile data
- be a PWA (installable, offline drafts and outbox)
- render Ge'ez correctly with self-hosted fonts
- serve `/{lang}/` URLs for hr/om/am/en
- meet WCAG 2.2 AA
- ship zero third-party scripts

Filing and tracking should still work if JavaScript fails to load (progressive enhancement), because pages that are server-rendered first are fastest on 2G/3G.

## Options considered
| Criterion (weight) | A. Next.js 16 (React, SSR/static, self-hosted Node) | B. Laravel Blade + Livewire/Alpine (served by the API app) | C. Astro + React islands |
|---|---|---|---|
| C1 Fit (20) | 5 — SSR + client wizard, PWA, i18n routing, shares components with staff console | 4 — very fast to build; but couples web UI to API deploys; Livewire round-trips per interaction hurt on bad networks | 4 — excellent static pages; wizard/tracker need islands |
| C2 Security (15) | 4 — CSP with nonces; keep server actions off (API-only) | 4 | 4 |
| C3 LTS (10) | 4 — Active/Maintenance LTS policy ([Next.js support policy](https://nextjs.org/support-policy)) | 4 | 3 |
| C4 i18n (10) | 5 — locale routing, ICU via `next-intl`/FormatJS | 4 | 4 |
| C5 Low bandwidth (10) | 4 — SSR + route-level code splitting; must police bundle size | 4 — small JS but chatty | 5 — near-zero JS by default |
| C6 In-country (10) | 5 — `output: standalone`, no Vercel needed | 5 | 5 |
| C7 Local devs (10) | 4 | 4 | 3 |
| C8 Team strength (15) | 5 | 5 | 3 |
| **Score /100** | **91** | **85** | **77** |

## Decision
We will build the citizen portal in **Next.js (current LTS major) with the App Router**:
- self-hosted with `output: "standalone"` behind our nginx; no Vercel and no image CDN
- talks only to the public REST API
- **no Server Actions** (one API surface to secure)
- strict CSP with nonces; no third-party origins
- **performance budget:** ≤ 170 KB compressed JS on first load of the filing flow; LCP < 2.5 s on simulated "Slow 4G" (enforced in CI with Lighthouse, self-hosted)
- PWA through a hand-written service worker (no Workbox CDN)
- anonymous drafts stored only on the device (IndexedDB, encrypted with a key held in memory, cleared after submit)

## Consequences
- Positive: one React design system for citizen, staff and admin (ADR-0008); reuse of the Gate D prototype's components and i18n keys.
- Negative: Node.js runtime to operate in addition to PHP. Mitigation: the same container platform; Node 24 LTS until April 2028.
- Follow-ups: decide on the i18n library in Phase 1A (FormatJS/ICU MessageFormat, so translators get plural/gender support in Harari and Oromo).

## Sources
- [Next.js support policy](https://nextjs.org/support-policy) — accessed 2026-12-09
- [Node.js release schedule](https://nodejs.org/en/about/previous-releases) — accessed 2026-12-09
