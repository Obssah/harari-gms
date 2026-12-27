# Architecture Decision Records

Each significant decision is recorded as an ADR (a lightweight MADR-style template, see [`0000-template.md`](0000-template.md)).
Status flow: **Proposed** → (Gate 0 approval) **Accepted** → later **Superseded by ADR-NNNN** if changed.

**Supersede rule:** a decision is never edited away. A new ADR records the new decision and says what changed. The old ADR keeps its text, gets a "Superseded by" status and a one-line banner, and stays in the index. Small clarifications that do not change the decision are added to the old ADR as a dated **Amendment**.

**Gate 0 was approved by Obssa on 2026-12-09.** All Phase 0 ADRs are now **Accepted**, except 0007, 0008 and 0010, which are superseded. Some carry a client confirmation that is still open; it is named in the ADR's status line.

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
| [0001](0001-architecture-style.md) | Architecture style: API-first modular monolith (amended: one application layer for all entry points) | Accepted |
| [0002](0002-backend-framework.md) | Backend framework: Laravel 13 on PHP 8.4 | Accepted |
| [0003](0003-database.md) | Database: PostgreSQL 18 (amended: database roles, RLS) | Accepted |
| [0004](0004-cache-and-queue.md) | Cache, sessions, queues: Valkey 8 | Accepted |
| [0005](0005-search.md) | Search: PostgreSQL full-text + pgvector first | Accepted |
| [0006](0006-object-storage.md) | Evidence/object storage: self-hosted S3 API (host-run Ceph RGW, else SeaweedFS), app-level encryption | Accepted |
| [0007](0007-citizen-web.md) | ~~Citizen web portal: Next.js~~ | Superseded by 0021 |
| [0008](0008-staff-admin-console.md) | ~~Staff + admin console: React SPA~~ | Superseded by 0022 |
| [0009](0009-mobile-app.md) | Mobile app: React Native (Expo, locally built) | Accepted |
| [0010](0010-staff-identity.md) | ~~Staff identity: Keycloak~~ | Superseded by 0023 |
| [0011](0011-file-scanning.md) | Upload scanning and disarm: ClamAV 1.4 LTS + re-rendering CDR | Accepted |
| [0012](0012-ai-serving.md) | AI serving: self-hosted Python inference sidecar | Accepted |
| [0013](0013-hosting-waf-ddos.md) | Hosting, WAF, DDoS: in-country, no Cloudflare | Accepted |
| [0014](0014-anti-abuse.md) | Anti-abuse without reCAPTCHA: proof-of-work + rate limits | Accepted |
| [0015](0015-observability.md) | Observability: self-hosted, no third-party SDKs | Accepted |
| [0016](0016-telegram-channel.md) | Telegram channel: off at launch; limited mode only after legal clearance | Accepted (needs client approval to switch on) |
| [0017](0017-receipt-credential.md) | Anonymous receipt credential: 16 chars + PIN vs ASVS 128-bit rule | Accepted: 16 chars + PIN |
| [0018](0018-ci-cd.md) | Source hosting and CI/CD: GitHub + Actions; production deploys only from an in-country runner | Accepted |
| [0019](0019-reuse-strategy.md) | Reuse: clean Laravel 13 app + named parts ported from the Harari portals | Accepted |
| [0020](0020-two-site-split.md) | One codebase, two sites: citizen and staff hosts, sessions, DB roles | Accepted |
| [0021](0021-citizen-web.md) | Citizen web: server-rendered Blade + progressive enhancement + JSON API | Accepted |
| [0022](0022-staff-admin-console.md) | Staff + admin console: Filament 5 panels | Accepted |
| [0023](0023-staff-identity.md) | Staff identity: Laravel + Filament built-in MFA, step-up, passkeys later | Accepted; superseded by 0029 for the privileged roles' second factor |
| [0024](0024-staging-environment.md) | Staging: one small server, synthetic data only, SSH deploy with rollback | Accepted; location superseded in part by 0039, access by 0040 |
| [0025](0025-database-backups.md) | Database backups on the database host: pgBackRest for recovery, age-encrypted dumps offline | Accepted |
| [0026](0026-letter-pdf.md) | Letter PDFs: dompdf with embedded Noto fonts, QR codes with chillerlan/php-qrcode | Accepted |
| [0027](0027-desk-receipt-sms.md) | A desk filing's receipt reaches the citizen by SMS only, through the sealed receipt copy | Accepted |
| [0028](0028-staff-upload-temporary-files.md) | A file staff upload waits briefly in a Livewire temporary file on the staff-web VM, deleted once sealed | Accepted |
| [0029](0029-staff-security-keys.md) | Hardware security keys for the privileged staff roles, through web-auth/webauthn-lib behind our own Filament MFA provider | Accepted |
| [0030](0030-desk-paired-display.md) | A desk filing's receipt can be shown on a citizen display paired with the desk, sealed to a key only that display holds | Accepted |

| [0031](0031-mobile-app-after-first-release.md) | The mobile app ships after the first release (v1.1); the citizen web site, SMS and desk filing carry the launch | Accepted |
| [0032](0032-first-administrator.md) | The first administrator is made once by a console command, granted by a disabled installation account | Accepted |
| [0033](0033-staff-invitations.md) | A new staff account is asked for by one administrator, approved by another, and opened by a one-use invitation link sent to the joiner | Accepted |
| [0034](0034-staff-factor-reset.md) | A staff member who lost their authenticator app is reset by two administrators and starts again from a one-use link sent to their work address | Accepted |
| [0035](0035-official-named-at-filing.md) | The citizen may name the official at filing, from the officials an administrator lists for their office, and the case is about them from its first moment | Accepted |
| [0036](0036-sms-filing-and-status.md) | A citizen can file a short complaint and check a case's stage by text message, on a short code reached from both networks; every reply carries no case content | Accepted |
| [0037](0037-telegram-in-v11.md) | No Telegram bot in v1.1; ADR-0016's limited mode waits for counsel and the client's written approval, and starts as an information-only bot | Accepted |
| [0038](0038-voice-notes.md) | A citizen can record a voice note on the website or send one from their phone's recorder; it is kept as evidence, with a cleaned copy for staff, and transcribed by people | Accepted |
| [0039](0039-staging-on-shared-cpanel.md) | Staging runs on the portals' shared cPanel account, with its own PostgreSQL 18 and Valkey, until a staging VM is paid for (supersedes ADR-0024's location) | Accepted; basic auth superseded by 0040 |
| [0040](0040-staging-open-without-basic-auth.md) | Staging is open without basic auth, never indexed, and says on every page that it is a test site (supersedes ADR-0024's access rule) | Accepted; banner superseded by 0041 |
| [0041](0041-staging-test-banner-switch.md) | The staging test-site banner is a setting, off on the cPanel staging (supersedes ADR-0040's banner) | Accepted |
| [0042](0042-one-flat-design-system.md) | One flat design system for both sites, on the existing tokens | Superseded by 0043 |
| [0043](0043-flat-design-withdrawn.md) | The flat design system is withdrawn; the next look is chosen from mockups (supersedes ADR-0042) | Accepted |
| [0044](0044-warm-app-look.md) | The citizen site takes the warm app look chosen from the mockups: option A mixed with option C | Accepted |
| [0045](0045-regional-emblem-and-photographs.md) | The sites carry the regional emblem, redrawn as a vector from the picture supplied; free-licence photographs of Harar are allowed (supersedes two rules of ADR-0044) | Accepted |
| [0046](0046-citizen-accounts-with-a-password.md) | A citizen account has a password until SMS is connected, and after; the number stays "not proved" until a code proves it | Accepted; sign-in by email superseded by 0050 |
| [0047](0047-one-time-second-administrator.md) | A one-time second administrator: the one administrator's own account request, decided by the installation account with `gms:second-admin` | Accepted |
| [0048](0048-demo-staff-sign-in-on-staging.md) | Demo staff on a staging installation: one marked account per staff role from `gms:demo-staff`, and a one-click "Demo sign-in" button per account, never on production and never an administrator (supersedes in part Q301's rule and ADR-0023's sign-in, for staging demo accounts only) | Proposed |
| [0049](0049-cpanel-staging-deploy-only-key.md) | Staging on the cPanel account deploys from GitHub through a deploy-only key: the job `deploy-cpanel` asks only "deploy <commit>" (the head of main) or "rollback", and the server builds the commit itself (supersedes in part ADR-0039's full deploy key, for the cPanel account only) | Accepted |
| [0050](0050-citizen-sign-in-by-mobile-number-only.md) | A citizen signs in with the Ethiopian mobile number only, in a box with +251 fixed in front; an email address is kept, optional, for a forgotten password (supersedes in part ADR-0046's sign-in by email) | Accepted |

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
