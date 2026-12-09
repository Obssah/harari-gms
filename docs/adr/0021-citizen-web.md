# ADR-0021: Citizen web: server-rendered Laravel Blade with progressive enhancement, plus a JSON API

- **Status:** Proposed (direction approved by Obssa, 2026-12-09). **Supersedes ADR-0007.**
- **Date:** 2026-12-09
- **Deciders:** Obssa
- **Related:** ADR-0001, ADR-0009, ADR-0019, ADR-0020; screens A01–A30; prototype `design/prototype/`

## Context
The needs are the same as in ADR-0007. The citizen portal must:
- work on low-end Android phones over slow or intermittent mobile data
- be installable and keep offline drafts and an outbox
- render Ge'ez with self-hosted fonts and serve `/{lang}/` URLs
- meet WCAG 2.2 AA and ship no third-party scripts
- let people file and track even when JavaScript fails

ADR-0007 chose Next.js (91) over Laravel Blade + Livewire (85). **Two things have changed since:**
1. **Reuse.** ADR-0019 brings in working Blade and Laravel parts from the Harari portals: locale handling, the Ethiopian calendar, security headers and translations. A Next.js front end could reuse none of them, and would need a second runtime (Node.js), a second i18n system and a second copy of the validation rules.
2. **Livewire is not needed on the public site.** The ADR-0007 option B score was held down by Livewire round-trips on bad networks. Plain Blade forms with a little JavaScript avoid that: each wizard step is a normal form post, so there is no chatty connection.

## Options considered
| Criterion (weight) | A. Laravel Blade, progressive enhancement, service worker; no Livewire on public pages | B. Next.js 16 (ADR-0007) | C. Laravel Blade + Livewire |
|---|---|---|---|
| C1 Fit (20) | 5 — multi-step forms that work without JS; shares validation, policies and i18n with the staff site and the API | 4 — good wizard UX, but duplicates validation and i18n, and reuses no ported parts | 4 |
| C2 Security (15) | 5 — one runtime; strict CSP with nonces; no JS framework attack surface on public pages | 4 | 4 |
| C3 LTS (10) | 4 — Laravel 13 security fixes to Q1 2028 (ADR-0002) | 4 | 4 |
| C4 i18n (10) | 5 — Laravel translations + ICU-style plurals; Harari set-up already proven in the portals | 5 | 5 |
| C5 Low bandwidth (10) | 5 — HTML first; JS budget is small and optional | 4 | 3 — a server round trip per interaction |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 4 | 4 | 4 |
| C8 Team strength (15) | 5 — the team ships Blade sites today | 4 | 5 |
| **Score /100** | **96** | **84** | **85** |

## Decision
We will build the citizen site with **server-rendered Laravel Blade**, served by the citizen deployment of the one codebase (ADR-0020):
- **No Livewire or Filament on public pages.** Progressive enhancement uses small, self-hosted, vanilla JavaScript modules, for example the receipt copy button and the upload progress bar.
- **Wizard:** each step is a normal form post. Drafts for anonymous filers stay on the device (IndexedDB, encrypted with a key held in memory, cleared after submit), as ADR-0007 decided.
- **Service worker:** hand-written; offline pages, drafts and an outbox for submissions. No Workbox CDN.
- **Uploads:** resumable (tus) when JavaScript is available; a plain multipart form as fallback.
- **Performance budget:**
  - ≤ 50 KB compressed JavaScript on the filing flow (tighter than ADR-0007's 170 KB, because no framework ships)
  - LCP < 2.5 s on simulated "Slow 4G"
  - checked in CI with a self-hosted Lighthouse run (the ITA portal's `lighthouse.yml` is the starting point)
- **Language tags:** BCP 47 `har` (ISO 639-3) for Harari, with `om`, `am` and `en`. URLs are `/har/`, `/om/`, `/am/`, `/en/`. The Gate D prototype used `hr`, which is the code for **Croatian**: screen readers and browsers would treat Harari text as Croatian. The prototype is throwaway; the design docs and the real site use `har`.
- **JSON API:** `/api/v1` on the citizen host serves the mobile app (ADR-0009) and the SMS channel. It calls the same actions as the Blade controllers (ADR-0001). The OpenAPI 3.1 spec is written in Phase 1B.

## Consequences
- **Positive:**
  - One runtime (PHP) to run and patch; no Node.js server in production.
  - The smallest possible pages on 2G/3G.
  - Reuse of the ported portal parts.
- **Negative:**
  - The mobile app (React Native) no longer shares UI components with the web. It shares the OpenAPI-generated TypeScript client and the translation strings, exported from Laravel's language files.
  - Rich client behaviour, such as live validation, is written by hand in vanilla JavaScript. Mitigation: keep it small; the server is always the source of truth.
- **Follow-ups:**
  - Phase 1A: the i18n design (message format, plurals for Harari and Afaan Oromoo; export to the mobile app) and the JavaScript budget per page.
  - Phase 1A: update `docs/13-ux-design` to use `har`.

## Sources
- ADR-0007 (superseded) and its sources.
- [EIONET vocabulary: ISO 639-3 language codes](https://dd.eionet.europa.eu/vocabulary/common/iso639-3/view?page=117) — `har` Harari, valid since 20.03.2014 — accessed 2026-12-09 (via search result)
- [Localizely — language code `har`](https://localizely.com/language-code/har/) and [`hr`](https://localizely.com/language-code/hr/) — `hr` is the ISO 639-1 code for Croatian — accessed 2026-12-09
- The IANA subtag registry itself could not be reached from this environment; check it in Phase 1A.
