# Harari Regional Grievance Management System (GMS)

Client: Office of the President, Harari People's National Regional State.
Deliverables: a citizen web portal (PWA), a mobile app (Android-first), a staff case console and an admin console, all on one versioned API.

## Status — Gate 0 approved (2026-12-09); Phase 1A (system design) in progress
- **Gate D (UI/UX design): approved.**
- **Phase 0: done.** Start at [`docs/01-research/README.md`](docs/01-research/README.md), which has the findings and the decisions needed at Gate 0. It covers:
  - the benchmark report
  - the feature matrix
  - legal and standards
  - integrations and hosting
  - language AI
  - the top-10 risks
  - 24 stack ADRs in [`docs/adr/`](docs/adr/README.md)

The Gate D design is in:
- `design/prototype/index.html` — a clickable prototype of all 97 screens in Harari, Afaan Oromoo, Amharic and English. Open it from the folder; it runs offline.
- `docs/13-ux-design/` — brand (emblem redraw, "Jugol" palette), information architecture, feature → screen map, components, accessibility, content guide, Harari translator kit.

Next: Phase 1A system design (in progress, split into two lanes; see [`docs/00-collaboration.md`](docs/00-collaboration.md)), then 1B API, then Phase 2 applications. The stack (one Laravel 13 codebase serving a Blade citizen site and a Filament staff site, with parts ported from the Harari portals) was approved at Gate 0 on 2026-12-09; see [`docs/00-work-plan.md`](docs/00-work-plan.md) and ADR-0019 … ADR-0024.

## Layout
```
CLAUDE.md                   rules every Claude session follows (both accounts)
docs/00-work-plan.md        phases, gates and how we work
docs/00-collaboration.md    two people, lanes, claiming work, merging, IDs
docs/00-open-questions.md   questions for the client (never blocking)
docs/00-assumptions.md      assumptions in force
docs/01-research/           Phase 0 research, feature matrix, risks
docs/adr/                   architecture decision records
docs/13-ux-design/          Gate D design pack
design/prototype/           clickable prototype (design artefact, not production code)
tools/                      emblem generator, contrast checker, ADR score checker, feature-matrix builder
tests/prototype/            screen/language/viewport checks, axe-core scan, i18n kit builder
.github/                    CI (ci.yml), release on gate tags (release.yml), Dependabot, PR template
```

## CI/CD (ADR-0018)
- **CI** runs on every push and pull request:
  - ADR score arithmetic, relative links, and a privacy policy check (no external resources in the prototype, no trackers or CAPTCHA SaaS)
  - WCAG contrast
  - generated files kept up to date
  - every prototype screen × 4 languages × 2 viewports, plus an axe-core WCAG 2.2 AA scan
  - gitleaks secret scan
- **CD:** pushing a tag `gate-*` or `v*` re-runs CI, then publishes a GitHub Release with the offline prototype bundle, a docs snapshot and SHA-256 sums. From Phase 1B, `main` deploys to a staging server holding synthetic data only (ADR-0024). Production deploys run only from a self-hosted runner inside the in-country hosting. GitHub never holds production secrets or citizen data.

Run the same checks locally:
```bash
python3 tools/check_adr_scores.py && python3 tools/check_docs.py && python3 tools/contrast.py
cd tests/prototype && npm ci && npx playwright install chromium && npm run check && npm run axe
```

**Repository settings (one-time, on GitHub):** protect `main`. Require a pull request, the status checks *Docs, ADRs and policy*, *Prototype…* and *Secret scan*, and linear history. Enable Dependabot alerts and secret-scanning push protection.

Rules in force: synthetic data only · no third-party trackers · citizen data stays in Ethiopia · no Drupal/CiviCRM/S3/Azure/Cloudflare · **no USSD**.

## Backend (Phase 1B)
One Laravel 13 application at the repository root (`app/`, `config/`, `routes/`, `tests/` …), on PHP 8.4 and PostgreSQL 18. **`GMS_SITE`** chooses what a deployment is: `citizen`, `staff`, `worker`, `sender` or `scheduler` (ADR-0020). There is no default; a web request without a valid value fails. Each site registers only its own routes (`routes/citizen.php`, `routes/staff.php`).

```bash
composer install
cp .env.example .env && php artisan key:generate
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/pest
GMS_SITE=citizen php artisan serve
```

`tests/Architecture/` holds the layer rules of `docs/02-design/architecture.md` §4.1 and the project rules (no trackers or CAPTCHA packages, no client IP or user agent in the code, no database sessions). CI runs them in the *Backend* job.

**Staff site.** Filament and Livewire load only when `GMS_SITE=staff` (`App\Providers\StaffSiteServiceProvider`). The citizen site has no Livewire endpoint. Deploying the staff site needs one extra step:

```bash
GMS_SITE=staff php artisan filament:assets
```

Staff sign in with a password and a required authenticator app (ADR-0023). `tests/Staff/` runs the sign-in flow against PostgreSQL as the `gms_staff` role.
