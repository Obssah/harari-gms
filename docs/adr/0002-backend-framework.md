# ADR-0002: Backend framework: Laravel 13 on PHP 8.4

- **Status:** Accepted at Gate 0 (Obssa, 2026-12-09)
- **Date:** 2026-12-09
- **Deciders:** Ramin
- **Related:** ADR-0001, ADR-0003, ADR-0004

## Context
The backend needs:
- a state-machine workflow, queues and scheduled SLA jobs
- policies/ABAC, encrypted casts, signed URLs, localisation and a strong ORM
- a mature testing story

It must be maintainable by Ramin's team (PHP/Laravel and TS/Node strengths) and hand-over-able to Ethiopian developers.

## Options considered
| Criterion (weight) | A. Laravel 13 (PHP 8.4) | B. NestJS (Node 24 LTS, TypeScript) | C. Django 5.2 LTS (Python) |
|---|---|---|---|
| C1 Fit (20) | 5 — queues, scheduler, policies, encrypted casts, notifications, Horizon, Pest built in | 4 — good, but queues/scheduler/notifications assembled from libraries | 5 — admin, ORM, auth mature |
| C2 Security (15) | 4 — CSRF, hashing, encryption, signed URLs by default | 4 — depends on library choices | 5 — strong secure defaults |
| C3 LTS (10) | 4 — released 17 Mar 2026; bug fixes to Q3 2027, security fixes to Q1 2028 ([Laravel 13 release notes](https://laravel.com/docs/13.x/releases)). Plan an upgrade to 14 within the project | 4 — Node 24 supported to 30 Apr 2028 ([Node.js releases](https://nodejs.org/en/about/previous-releases)) | 5 — LTS line |
| C4 i18n (10) | 4 — JSON translations; `intl` ext for ICU plurals | 4 | 4 |
| C5 Low bandwidth (10) | 4 (API only — front-ends decide) | 4 | 4 |
| C6 In-country (10) | 5 | 5 | 5 |
| C7 Local devs (10) | 4 (⚠ A16) | 3 | 3 |
| C8 Team strength (15) | 5 | 4 | 2 |
| **Score /100** | **89** | **80** | **83** |

## Decision
We will use **Laravel 13 on PHP 8.4**:
- **Pest** for tests
- **Laravel Horizon** for queue supervision
- **spatie/laravel-model-states** (or an in-house state machine) for workflow
- **OpenAPI-first** contract

Upgrade policy: track Laravel's yearly major release. Laravel 13 security support ends Q1 2028, so plan the move to Laravel 14 within 12 months of its release.

## Consequences
- Positive: fastest path to a secure MVP with the team's main skill; rich ecosystem for queues, notifications, localisation.
- Negative: PHP is not used for the AI work, so AI runs as a Python sidecar (ADR-0012). The yearly major-upgrade cadence needs budgeted time.
- Follow-ups: pin package allow-list; Composer audit in CI; static analysis (PHPStan/Larastan, level max for domain modules).

## Sources
- [Laravel 13 release notes — support table](https://laravel.com/docs/13.x/releases) — accessed 2026-12-09
- [Laravel 12 release notes — 12.x bug fixes to 13 Aug 2026, security to 24 Feb 2027](https://laravel.com/docs/12.x/releases) — accessed 2026-12-09
- [Node.js release schedule](https://nodejs.org/en/about/previous-releases) — accessed 2026-12-09
