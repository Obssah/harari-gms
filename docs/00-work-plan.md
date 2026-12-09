# Work plan

How the Harari GMS is delivered. The plan follows the gated process in the agent prompt. **Work stops at every gate until Obssa approves it explicitly.**

## Phases and gates

| Step | What | Output | Status |
|---|---|---|---|
| Gate D | UI/UX design first: all 97 screens, brand, 4 languages | `design/prototype/`, `docs/13-ux-design/` | ✅ Approved |
| Phase 0 → **Gate 0** | Research: benchmarks, feature matrix, legal and standards, integrations and hosting, language AI, risks, stack ADRs | `docs/01-research/`, `docs/adr/` | ⏳ **Awaiting approval** |
| Phase 1A → Gate 1A | System design. No production code yet. | Architecture (C4), domain model and case state machine, data model with field-level encryption, threat model + ASVS mapping, DPIA draft, SLA/escalation design, notification design, i18n design, hosting requirements annex | Not started |
| Phase 1B → Gate 1B | Backend + API | OpenAPI 3.1 and AsyncAPI specs, Laravel modular monolith, Postgres schema, auth (Keycloak, OTP, receipt + PIN), tests including the "official never sees own case" leak tests, CI jobs for the backend | Not started |
| Phase 2 | Applications | Citizen PWA (Next.js), staff/admin console (React), mobile app (React Native), SMS channel, pilot deployment in-country | Not started |

## Decisions open at Gate 0
1. Stack ADR-0001 … ADR-0016 and ADR-0018: approve, or change any layer.
2. ADR-0017: receipt length. Either 16 characters + PIN with a documented ASVS deviation, or 20 or 26 characters.
3. The 11 challenged priorities in [`01-research/feature-matrix.md`](01-research/feature-matrix.md).
4. Send LQ-01 … LQ-21 to the client's counsel. Start the long-lead items: ECA registration, Fayda partner portal, SMS short code, hosting quotes.

## How we work
- **Repository:** `github.com/Obssah/harari-gms`. Obssa is the sole author of every commit, and no co-author trailers are added.
- **Branches:** one per piece of work, e.g. `phase-1a/threat-model`. Changes merge into `main` by pull request, and only when CI is green (see the README "CI/CD" section).
- **Gates:** each gate ends with a summary, the decisions needed, and a `gate-*` tag. The tag publishes a release snapshot.
- **Decisions:** every significant decision gets an ADR in `docs/adr/`, scored the same way and checked by `tools/check_adr_scores.py`.
- **Questions:** open questions and assumptions are logged in `docs/00-open-questions.md` and `docs/00-assumptions.md`. Work never waits on an answer; we use the logged assumption until the client replies.
- **Rules that never change:**
  - synthetic data only
  - no trackers or foreign SaaS for citizen data
  - citizen data stays in Ethiopia
  - no Drupal, CiviCRM, S3, Azure Blob or Cloudflare
  - no USSD
  - Harari text comes from human translators only
