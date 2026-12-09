# Architecture Decision Records

Each significant decision is recorded as an ADR (a lightweight MADR-style template, see [`0000-template.md`](0000-template.md)).
Status flow: **Proposed** → (Gate 0 approval) **Accepted** → later **Superseded by ADR-NNNN** if changed.

**Supersede rule:** a decision is never edited away. A new ADR records the new decision and says what changed. The old ADR keeps its text, gets a "Superseded by" status and a one-line banner, and stays in the index. Small clarifications that do not change the decision are added to the old ADR as a dated **Amendment**.

All Phase 0 ADRs are **Proposed** until Ramin and the client approve them at Gate 0.

## How stack options were scored

The brief's §6 stack lines were blank, so every layer compares at least two options against the same criteria:

| # | Criterion | Weight | What "5" means |
|---|---|---|---|
| C1 | Fit for case management / this workload | 20 | Built-in support for the patterns we need (state machines, queues, RBAC, audit, files) |
| C2 | Security track record and secure defaults | 15 | Mature, secure-by-default, active security process |
| C3 | Long-term support (LTS) | 10 | Published support window covering go-live + 2 years |
| C4 | Ge'ez / i18n support | 10 | Unicode-correct, ICU, locale plurals, Ethiopic fonts work |
| C5 | Low-bandwidth friendliness | 10 | Small payloads, server rendering, works on 3G/2G |
| C6 | In-country hostable, no foreign SaaS dependency | 10 | Runs fully on our own servers in Ethiopia |
| C7 | Local developer availability (Ethiopia) | 10 | Easy to hire/hand over (⚠ assumption A16: no reliable labour-market data found) |
| C8 | Lead engineer strength (PHP/Laravel + Filament, JS/TS, React/Next.js, Node.js, MySQL/PostgreSQL) | 15 | Ramin's team can build and maintain it now |

Score = Σ(weight × score 1–5) / 5 → out of 100. Scores are judgement calls, explained in each ADR; the weights are open for Ramin to change.

**Banned by the brief, never scored:** Drupal, CiviCRM, Amazon S3, Azure Blob Storage, Cloudflare. **Out of scope:** USSD.

## Index

| ADR | Title | Status |
|---|---|---|
| [0001](0001-architecture-style.md) | Architecture style: API-first modular monolith (amended: one application layer for all entry points) | Proposed |
| [0002](0002-backend-framework.md) | Backend framework: Laravel 13 on PHP 8.4 | Proposed |
| [0003](0003-database.md) | Database: PostgreSQL 18 (amended: database roles, RLS) | Proposed |
| [0004](0004-cache-and-queue.md) | Cache, sessions, queues: Valkey 8 | Proposed |
| [0005](0005-search.md) | Search: PostgreSQL full-text + pgvector first | Proposed |
| [0006](0006-object-storage.md) | Evidence/object storage: self-hosted S3 API (host-run Ceph RGW, else SeaweedFS), app-level encryption | Proposed |
| [0007](0007-citizen-web.md) | ~~Citizen web portal: Next.js~~ | Superseded by 0021 |
| [0008](0008-staff-admin-console.md) | ~~Staff + admin console: React SPA~~ | Superseded by 0022 |
| [0009](0009-mobile-app.md) | Mobile app: React Native (Expo, locally built) | Proposed |
| [0010](0010-staff-identity.md) | ~~Staff identity: Keycloak~~ | Superseded by 0023 |
| [0011](0011-file-scanning.md) | Upload scanning and disarm: ClamAV 1.4 LTS + re-rendering CDR | Proposed |
| [0012](0012-ai-serving.md) | AI serving: self-hosted Python inference sidecar | Proposed |
| [0013](0013-hosting-waf-ddos.md) | Hosting, WAF, DDoS: in-country, no Cloudflare | Proposed |
| [0014](0014-anti-abuse.md) | Anti-abuse without reCAPTCHA: proof-of-work + rate limits | Proposed |
| [0015](0015-observability.md) | Observability: self-hosted, no third-party SDKs | Proposed |
| [0016](0016-telegram-channel.md) | Telegram channel: off at launch; limited mode only after legal clearance | Proposed (needs client approval) |
| [0017](0017-receipt-credential.md) | Anonymous receipt credential: 16 chars + PIN vs ASVS 128-bit rule | Proposed (**Ramin decides at Gate 0**) |
| [0018](0018-ci-cd.md) | Source hosting and CI/CD: GitHub + Actions; production deploys only from an in-country runner | Proposed |
| [0019](0019-reuse-strategy.md) | Reuse: clean Laravel 13 app + named parts ported from the Harari portals | Proposed (direction approved 2026-12-09) |
| [0020](0020-two-site-split.md) | One codebase, two sites: citizen and staff hosts, sessions, DB roles | Proposed (direction approved 2026-12-09) |
| [0021](0021-citizen-web.md) | Citizen web: server-rendered Blade + progressive enhancement + JSON API | Proposed (direction approved 2026-12-09) |
| [0022](0022-staff-admin-console.md) | Staff + admin console: Filament 5 panels | Proposed (direction approved 2026-12-09) |
| [0023](0023-staff-identity.md) | Staff identity: Laravel + Filament built-in MFA, step-up, passkeys later | Proposed (direction approved 2026-12-09) |
| [0024](0024-staging-environment.md) | Staging: one small server, synthetic data only, SSH deploy with rollback | Proposed (direction approved 2026-12-09) |

Run `python3 tools/check_adr_scores.py` to recompute every score table.

## Resulting stack at a glance

```mermaid
flowchart LR
  subgraph Clients
    WEB[Citizen browser<br/>Blade pages, service worker]
    APP[Mobile app<br/>React Native]
    STAFFB[Staff browser<br/>office network / VPN]
    SMS[SMS gateway]
    TG[Telegram bot<br/>off at launch]
  end
  subgraph DC["In-country data centre (primary) + DR site in Ethiopia"]
    WAF[nginx + Coraza WAF<br/>rate limits, ALTCHA PoW]
    subgraph LARAVEL["One Laravel 13 codebase, two sites"]
      CIT[Citizen site<br/>Blade + /api/v1]
      STF[Staff site<br/>Filament 5 panels<br/>built-in MFA + step-up]
      CORE[Application layer<br/>actions, policies, audit writer]
      WRK[Queue workers]
    end
    PG[(PostgreSQL 18 + pgvector<br/>per-site roles, RLS)]
    VK[(Valkey<br/>cache/queues)]
    OBJ[(S3-compatible store<br/>Ceph RGW or SeaweedFS<br/>app-encrypted evidence)]
    AV[ClamAV + CDR]
    AI[AI sidecar<br/>Python, self-hosted models]
    OBS[Prometheus / Grafana / Loki<br/>GlitchTip]
  end
  WEB & APP & SMS & TG --> WAF --> CIT
  STAFFB --> WAF --> STF
  CIT & STF & WRK --> CORE
  CORE --> PG & VK & OBJ & AV & AI
  CIT -.-> FAYDA[Fayda eSignet<br/>OIDC]
```
