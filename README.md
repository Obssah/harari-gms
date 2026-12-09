# Harari Regional Grievance Management System (GMS)

Client: Office of the President, Harari People's National Regional State.
Deliverables: a citizen web portal (PWA), a mobile app (Android-first), a staff case console and an admin console, all on one versioned API.

## Status — Phase 0 (research) complete, Gate 0 awaiting approval
- **Gate D (UI/UX design): approved.**
- **Phase 0: done.** Start at [`docs/01-research/README.md`](docs/01-research/README.md), which has the findings and the decisions needed at Gate 0. It covers:
  - the benchmark report
  - the feature matrix
  - legal and standards
  - integrations and hosting
  - language AI
  - the top-10 risks
  - 17 stack ADRs in [`docs/adr/`](docs/adr/README.md)

The Gate D design is in:
- `design/prototype/index.html` — a clickable prototype of all 97 screens in Harari, Afaan Oromoo, Amharic and English. Open it from the folder; it runs offline.
- `docs/13-ux-design/` — brand (emblem redraw, "Jugol" palette), information architecture, feature → screen map, components, accessibility, content guide, Harari translator kit.

After Gate 0 approval: Phase 1A system design, then 1B API, then Phase 2 applications, as set out in the agent prompt.

## Layout
```
docs/00-open-questions.md   questions for the client (never blocking)
docs/00-assumptions.md      assumptions in force
docs/01-research/           Phase 0 research, feature matrix, risks
docs/adr/                   architecture decision records
docs/13-ux-design/          Gate D design pack
design/prototype/           clickable prototype (design artefact, not production code)
tools/                      emblem generator, contrast checker, ADR score checker, feature-matrix builder
tests/prototype/            screen/language/viewport checks, axe-core scan, i18n kit builder
```

Rules in force: synthetic data only · no third-party trackers · citizen data stays in Ethiopia · no Drupal/CiviCRM/S3/Azure/Cloudflare · **no USSD**.
